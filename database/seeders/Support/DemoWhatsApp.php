<?php

namespace Database\Seeders\Support;

use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Enums\WhatsAppCampaignStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\Business;
use App\Models\CustomerOptout;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAlert;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppOptoutService;
use App\Services\Operations\WhatsApp\WhatsAppRecipes;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use App\Support\DemoAccess;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A demo business's WhatsApp: a simulated number (DemoAccess, so nothing
 * is ever sent to Meta), approved templates, running automations, six
 * weeks of order messages, live conversations and two campaigns.
 */
class DemoWhatsApp
{
    /** The automations a busy shop runs. */
    private const ACTIVE = [
        'order_received', 'confirmation_reminder', 'no_answer_followup', 'order_shipped', 'out_for_delivery',
        'delivery_failed', 'order_delivered', 'where_is_my_order', 'confirm_by_text', 'new_contact_welcome', 'talk_to_human',
    ];

    private WhatsAppAccount $account;

    /** @var Collection<string, WhatsAppTemplate> */
    private Collection $templates;

    /** @var array<string, WhatsAppChat> */
    private array $chats = [];

    /** @var array<int, int> automation id => messages sent */
    private array $sentBy = [];

    private int $sequence = 0;

    public function __construct(
        private readonly WhatsAppTemplateService $templateService,
        private readonly WhatsAppRecipes $recipes,
    ) {}

    /** @param  list<User>  $agents */
    public function seed(Business $business, User $admin, array $agents): void
    {
        $this->chats = [];
        $this->sentBy = [];

        $this->account = WhatsAppAccount::create([
            'business_id' => $business->id,
            'waba_id' => "demo-{$business->id}",
            'phone_number_id' => "demo-{$business->id}",
            'display_phone_number' => '+212 5'.MoroccanData::digits(2).'-'.MoroccanData::digits(6),
            'verified_name' => $business->name,
            'access_token' => DemoAccess::credential(),
            'status' => 'active',
            'quality_rating' => 'GREEN',
            'messaging_tier' => 'TIER_10K',
            'is_default' => true,
            'auto_confirmation_enabled' => true,
            'last_synced_at' => now()->subMinutes(12),
        ]);

        $this->recipes->install($this->account);
        $this->approveTemplates();

        $automations = WhatsAppAutomation::withoutGlobalScopes()->where('whatsapp_account_id', $this->account->id)->get()->keyBy('recipe');
        WhatsAppAutomation::withoutGlobalScopes()->where('whatsapp_account_id', $this->account->id)->whereIn('recipe', self::ACTIVE)->update(['is_active' => true]);

        $orders = Order::withoutGlobalScopes()
            ->with(['items', 'store', 'deliveryAccount.courier'])
            ->where('business_id', $business->id)
            ->where('is_test', false)
            ->where('is_blacklist_flagged', false)
            ->where('ordered_at', '>=', now()->subDays(42))
            ->orderBy('ordered_at')
            ->get();

        foreach ($orders as $order) {
            $this->orderMessages($order, $automations);
        }

        $this->campaigns($business, $admin);
        $this->conversations($business, $orders, $agents);

        foreach ($this->sentBy as $id => $count) {
            WhatsAppAutomation::withoutGlobalScopes()->whereKey($id)->update(['sent_count' => $count]);
        }

        foreach ($this->chats as $chat) {
            $chat->save();
        }

        $business->update(['whatsapp_monthly_budget' => 60]);
    }

    private function approveTemplates(): void
    {
        $this->templates = WhatsAppTemplate::withoutGlobalScopes()->where('whatsapp_account_id', $this->account->id)->get()->keyBy('name');

        foreach ($this->templates as $name => $template) {
            // One still in review and one draft, as in real life.
            $status = match ($name) {
                'reorder_reminder' => WhatsAppTemplateStatus::PENDING,
                'vip_confirmation' => WhatsAppTemplateStatus::DRAFT,
                default => WhatsAppTemplateStatus::APPROVED,
            };

            $template->forceFill([
                'status' => $status,
                'meta_template_id' => $status === WhatsAppTemplateStatus::DRAFT ? null : "demo-{$template->id}",
                'submitted_at' => $status === WhatsAppTemplateStatus::DRAFT ? null : now()->subDays($status === WhatsAppTemplateStatus::PENDING ? 0 : 60),
                'reviewed_at' => $status === WhatsAppTemplateStatus::APPROVED ? now()->subDays(59) : null,
            ])->save();
        }

        $this->account->update([
            'confirmation_template_id' => $this->templates['order_confirmation']->id,
            'thank_you_template_id' => $this->templates['order_confirmed']->id,
        ]);
    }

    /**
     * What the automations wrote about one order, and the customer's tap.
     *
     * @param  Collection<string, WhatsAppAutomation>  $automations
     */
    private function orderMessages(Order $order, Collection $automations): void
    {
        $confirmation = $this->template('order_confirmation', $order, $order->ordered_at->copy()->addMinute(), $automations['order_received'] ?? null);
        $confirmed = in_array($order->confirmation_status, OrderConfirmationStatus::confirmedByCustomer(), true);

        if ($confirmation->status === WhatsAppMessageStatus::READ && ($confirmed || $order->confirmation_status === OrderConfirmationStatus::CANCELLED) && MoroccanData::chance(65)) {
            $this->tap($order, $confirmation, $confirmed ? 'Confirmer' : 'Annuler', $confirmed ? 'confirm' : 'cancel');
        }

        if ($order->shipped_at === null) {
            return;
        }

        if ($order->delivery_account_id !== null) {
            $this->template('order_shipped', $order, $order->shipped_at->copy()->addMinutes(2), $automations['order_shipped'] ?? null);
        }

        if ($order->delivery_status === OrderDeliveryStatus::DELIVERED) {
            $this->template('order_delivered', $order, $order->updated_at->copy()->addMinutes(3), $automations['order_delivered'] ?? null);
        } elseif ($order->delivery_status === OrderDeliveryStatus::OUT_FOR_DELIVERY) {
            $this->template('delivery_today', $order, now()->subMinutes(random_int(60, 300)), $automations['out_for_delivery'] ?? null);
        } elseif ($order->delivery_status === OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED) {
            $this->template('delivery_failed', $order, now()->subMinutes(random_int(60, 600)), $automations['delivery_failed'] ?? null);
        }
    }

    private function template(string $name, Order $order, CarbonInterface $at, ?WhatsAppAutomation $automation): WhatsAppMessage
    {
        $template = $this->templates[$name];

        if ($automation !== null) {
            $this->sentBy[$automation->id] = ($this->sentBy[$automation->id] ?? 0) + 1;
        }

        return $this->out($order->customer_phone, $at, [
            'order_id' => $order->id,
            'template_id' => $template->id,
            'automation_id' => $automation?->id,
            'type' => 'template',
            'body' => $this->templateService->render($template->body, $this->templateService->valuesFor($order)),
            'billing_category' => $template->category->value,
            'billed' => true,
        ], $order->customer_name);
    }

    private function tap(Order $order, WhatsAppMessage $parent, string $label, string $payload): void
    {
        $this->in($order->customer_phone, $parent->created_at->copy()->addMinutes(random_int(2, 50)), $label, [
            'order_id' => $order->id,
            'template_id' => $parent->template_id,
            'type' => 'button',
            'button_payload' => $payload,
            'reply_to_meta_message_id' => $parent->meta_message_id,
        ], $order->customer_name);
    }

    /**
     * Today's inbox: conversations a visitor can read from start to end.
     *
     * @param  Collection<int, Order>  $orders
     * @param  list<User>  $agents
     */
    private function conversations(Business $business, Collection $orders, array $agents): void
    {
        $used = [];
        $pick = function (callable $test, int $minutesAgo) use ($orders, &$used): ?Order {
            // Its automatic messages came before the conversation.
            $before = now()->subMinutes($minutesAgo + 75);
            $order = $orders->reverse()->first(fn (Order $o): bool => ! isset($used[$o->customer_phone_hash]) && $o->updated_at->lt($before) && $test($o));

            if ($order !== null) {
                $used[$order->customer_phone_hash] = true;
            }

            return $order;
        };

        $travelling = [OrderDeliveryStatus::IN_TRANSIT, OrderDeliveryStatus::OUT_FOR_DELIVERY, OrderDeliveryStatus::AWAITING_PICKUP, OrderDeliveryStatus::READY_FOR_PICKUP];
        $open = fn (Order $o): bool => in_array($o->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true);

        // Which order, minutes since the last line, unread, then who says what.
        /** @var list<array{(callable(Order): bool)|null, int, int, list<array{string, string}>}> $scripts */
        $scripts = [
            [fn (Order $o) => in_array($o->delivery_status, $travelling, true), 4, 1, [
                ['in', 'Salam, fin wslat commande dyali ?'],
                ['out', 'Bonjour ! Votre colis est en route, le livreur vous appelle avant de passer.'],
                ['in', 'D\'accord merci, je suis à la maison après 18h'],
            ]],
            [$open, 11, 2, [
                ['in', 'Bonjour, est-ce que je peux changer la taille svp ?'],
                ['in', 'Je préfère un plus grand'],
            ]],
            [fn (Order $o) => $o->delivery_status === OrderDeliveryStatus::DELIVERED, 26, 0, [
                ['in', 'Commande bien reçue, très bonne qualité 👍'],
                ['out', 'Merci beaucoup pour votre confiance ! 🙏'],
                ['in', 'Je vais en parler à ma sœur, elle veut le même'],
                ['out', 'Avec plaisir, elle peut commander ici directement.'],
            ]],
            [null, 38, 1, [
                ['in', 'Salam, chhal taman dyal livraison l Agadir ?'],
            ]],
            [$open, 55, 0, [
                ['in', 'Je peux payer à la livraison ?'],
                ['out', 'Oui, vous payez en espèces quand vous recevez le colis.'],
                ['in', 'Parfait, je confirme'],
                ['out', 'Merci, votre commande est notée. Livraison sous 24 à 48h.'],
            ]],
            [fn (Order $o) => $o->confirmation_status === OrderConfirmationStatus::CONFIRMED, 95, 1, [
                ['in', 'مرحبا، ممكن توصلوها غدا فالصباح؟'],
            ]],
            [fn (Order $o) => in_array($o->delivery_status, $travelling, true), 140, 0, [
                ['in', 'Le livreur peut passer au bureau ?'],
                ['out', 'Bien sûr, envoyez-nous l\'adresse et nous prévenons le livreur.'],
                ['in', 'Immeuble en face de la poste, 2ème étage'],
                ['out', 'C\'est noté, merci !'],
            ]],
            [null, 210, 0, [
                ['in', 'Bonjour, vous avez un magasin ?'],
                ['out', 'Bonjour ! Nous vendons en ligne et livrons partout au Maroc, paiement à la livraison.'],
                ['in', 'Ok merci'],
            ]],
            [fn (Order $o) => $o->delivery_status === OrderDeliveryStatus::DELIVERED, 330, 1, [
                ['in', 'Bonjour, je voudrais commander encore 2 pièces du même produit'],
            ]],
        ];

        foreach ($scripts as $n => [$test, $minutesAgo, $unread, $lines]) {
            $order = $test === null ? null : $pick($test, $minutesAgo);

            if ($test !== null && $order === null) {
                continue;
            }

            $phone = $order->customer_phone ?? MoroccanData::phone();
            $name = $order->customer_name ?? MoroccanData::name();
            $agent = $agents[$n % count($agents)];
            $at = now()->subMinutes($minutesAgo + 6 * (count($lines) - 1));

            foreach ($lines as [$side, $text]) {
                $extra = ['order_id' => $order?->id, 'type' => 'text'];

                $side === 'in'
                    ? $this->in($phone, $at, $text, $extra, $name)
                    : $this->out($phone, $at, [...$extra, 'body' => $text, 'sent_by' => $agent->id, 'billing_category' => 'service', 'billed' => false], $name, WhatsAppMessageStatus::READ);

                $at = $at->copy()->addMinutes(6);
            }

            $this->chat($phone, $name)->unread_count = $unread;

            if ($n === 1 || $n === 5) {
                WhatsAppAlert::create([
                    'business_id' => $business->id,
                    'whatsapp_account_id' => $this->account->id,
                    'order_id' => $order?->id,
                    'customer_phone' => $phone,
                    'customer_phone_hash' => WhatsAppOptoutService::hash($phone),
                    'reason' => 'agent',
                    'message' => $lines[0][1],
                ]);
            }
        }
    }

    private function campaigns(Business $business, User $admin): void
    {
        $customers = $business->customers()->withoutGlobalScopes()->where('is_blacklisted', false)->orderBy('id')->get();
        $template = $this->templates['cross_sell'];

        foreach ([['Offre de fin d\'année', 6, 110], ['Nouveautés de la semaine', 20, 85]] as [$name, $daysAgo, $size]) {
            $started = now()->subDays($daysAgo)->setTime(18, 0);
            $recipients = $customers->random(min($size, $customers->count()));

            $campaign = $this->campaign($business, $admin, $template, $name, WhatsAppCampaignStatus::DONE, [
                'recipients_count' => $recipients->count(),
                'started_at' => $started,
                'finished_at' => $started->copy()->addMinutes(4),
            ], $started);

            foreach ($recipients->values() as $i => $customer) {
                $at = $started->copy()->addSeconds($i * 2);
                $message = $this->out($customer->phone, $at, [
                    'template_id' => $template->id,
                    'campaign_id' => $campaign->id,
                    'type' => 'template',
                    'body' => $this->templateService->render($template->body, ['customer_name' => explode(' ', $customer->name)[0], 'product' => 'votre dernier achat', 'store_name' => $business->name]),
                    'billing_category' => 'marketing',
                    'billed' => true,
                ], $customer->name);

                $button = $message->status === WhatsAppMessageStatus::READ && MoroccanData::chance(32)
                    ? MoroccanData::pick(['Voir les produits', 'Voir les produits', 'Parler à un conseiller'])
                    : null;
                $optedOut = $button === null && $message->status === WhatsAppMessageStatus::READ && MoroccanData::chance(2);
                $reply = $button === null ? null : $this->in($customer->phone, $at->copy()->addMinutes(random_int(3, 240)), $button, [
                    'type' => 'button', 'campaign_id' => $campaign->id, 'reply_to_meta_message_id' => $message->meta_message_id,
                ], $customer->name);

                WhatsAppCampaignRecipient::create([
                    'campaign_id' => $campaign->id,
                    'business_id' => $business->id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'phone_hash' => WhatsAppOptoutService::hash($customer->phone),
                    'city' => $customer->city,
                    'status' => WhatsAppCampaignRecipient::SENT,
                    'message_id' => $message->id,
                    'reply_message_id' => $reply?->id,
                    'clicked_button' => $button,
                    'replied_at' => $reply?->created_at,
                    'opted_out_at' => $optedOut ? $at->copy()->addMinutes(30) : null,
                ]);

                if ($optedOut) {
                    CustomerOptout::firstOrCreate(
                        ['business_id' => $business->id, 'phone_hash' => WhatsAppOptoutService::hash($customer->phone)],
                        ['phone' => $customer->phone, 'source' => CustomerOptout::SOURCE_REPLY, 'opted_out_at' => $at->copy()->addMinutes(30)],
                    );
                }
            }
        }

        $this->campaign($business, $admin, $template, 'Fidélité : clients livrés', WhatsAppCampaignStatus::DRAFT, [], now()->subHours(3));
    }

    /** @param  array<string, mixed>  $extra */
    private function campaign(Business $business, User $admin, WhatsAppTemplate $template, string $name, WhatsAppCampaignStatus $status, array $extra, CarbonInterface $at): WhatsAppCampaign
    {
        $campaign = (new WhatsAppCampaign)->forceFill([
            'business_id' => $business->id,
            'whatsapp_account_id' => $this->account->id,
            'template_id' => $template->id,
            'created_by_user_id' => $admin->id,
            'name' => $name,
            'status' => $status,
            'audience_type' => WhatsAppCampaign::AUDIENCE_CUSTOMERS,
            'audience' => ['cities' => [], 'store_ids' => [], 'delivered' => true, 'last_order' => 'any', 'days' => 90],
            'variables' => [
                'customer_name' => ['source' => 'first_name', 'text' => ''],
                'product' => ['source' => 'last_product', 'text' => ''],
                'store_name' => ['source' => 'last_store', 'text' => ''],
            ],
            'respect_quiet_hours' => true,
            ...$extra,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $campaign->save();

        return $campaign;
    }

    /** @param  array<string, mixed>  $attributes */
    private function out(string $phone, CarbonInterface $at, array $attributes, ?string $name, ?WhatsAppMessageStatus $status = null): WhatsAppMessage
    {
        $at = $this->past($at);
        $status ??= match (true) {
            MoroccanData::chance(78) => WhatsAppMessageStatus::READ,
            MoroccanData::chance(85) => WhatsAppMessageStatus::DELIVERED,
            default => WhatsAppMessageStatus::SENT,
        };
        $delivered = $status !== WhatsAppMessageStatus::SENT;

        return $this->write($phone, $at, $name, [
            'direction' => WhatsAppMessage::OUTBOUND,
            'status' => $status,
            'sent_at' => $at,
            'delivered_at' => $delivered ? $at->copy()->addSeconds(3) : null,
            'read_at' => $status === WhatsAppMessageStatus::READ ? $this->past($at->copy()->addMinutes(random_int(1, 40))) : null,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function in(string $phone, CarbonInterface $at, string $body, array $attributes, ?string $name): WhatsAppMessage
    {
        return $this->write($phone, $this->past($at), $name, [
            'direction' => WhatsAppMessage::INBOUND,
            'status' => WhatsAppMessageStatus::RECEIVED,
            'body' => $body,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function write(string $phone, Carbon $at, ?string $name, array $attributes): WhatsAppMessage
    {
        $chat = $this->chat($phone, $name);

        $message = (new WhatsAppMessage)->forceFill([
            'business_id' => $this->account->business_id,
            'whatsapp_account_id' => $this->account->id,
            'chat_id' => $chat->id,
            'customer_phone' => $phone,
            'customer_phone_hash' => $chat->customer_phone_hash,
            'meta_message_id' => "wamid.demo.{$this->account->id}.".(++$this->sequence),
            ...$attributes,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
        $message->save();

        $inbound = $message->direction === WhatsAppMessage::INBOUND;

        if ($message->order_id !== null) {
            $chat->order_id = $message->order_id;
        }

        if ($inbound && ($chat->last_inbound_at === null || $at->gt($chat->last_inbound_at))) {
            $chat->last_inbound_at = $at;
        }

        if (($inbound || $message->campaign_id === null) && ($chat->last_message_at === null || $at->gte($chat->last_message_at))) {
            $chat->last_message_id = $message->id;
            $chat->last_message_at = $at;
        }

        return $message;
    }

    private function chat(string $phone, ?string $name): WhatsAppChat
    {
        $hash = WhatsAppOptoutService::hash($phone);

        return $this->chats[$hash] ??= WhatsAppChat::create([
            'business_id' => $this->account->business_id,
            'whatsapp_account_id' => $this->account->id,
            'customer_phone' => $phone,
            'customer_phone_hash' => $hash,
            'customer_name' => $name,
            'unread_count' => 0,
        ]);
    }

    private function past(CarbonInterface $at): Carbon
    {
        return Carbon::instance($at->isFuture() ? now()->subMinute() : $at);
    }
}
