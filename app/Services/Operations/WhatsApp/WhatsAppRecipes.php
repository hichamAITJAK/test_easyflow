<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppAutomationTrigger;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Collection;

/**
 * The ready-made automations (PRD 13.6): the gallery shows them, and every
 * linked number starts with them, switched off. Names and descriptions
 * are translation keys.
 */
class WhatsAppRecipes
{
    private const TOTAL_TO_CALL = 1000.0;

    public function __construct(private readonly WhatsAppTemplateService $templates) {}

    /**
     * Give a number its messages and its automations. Safe to run again:
     * what is already there, edited or not, is left alone.
     *
     * @return int how many automations were added
     */
    public function install(WhatsAppAccount $account): int
    {
        $this->templates->seedDefaults($account);

        $have = WhatsAppAutomation::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->whereNotNull('recipe')
            ->pluck('recipe')
            ->flip();
        $locale = User::where('business_id', $account->business_id)->orderBy('id')->value('locale');
        $added = 0;

        foreach ($this->for($account) as $recipe) {
            if ($have->has($recipe['key'])) {
                continue;
            }

            WhatsAppAutomation::withoutGlobalScopes()->create([
                'business_id' => $account->business_id,
                'whatsapp_account_id' => $account->id,
                'name' => __($recipe['name'], [], $locale),
                'recipe' => $recipe['key'],
                'trigger' => $recipe['flow']['nodes'][0]['data']['trigger'],
                'flow' => $recipe['flow'],
                'is_active' => false,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * Every recipe, wired to this number's own templates.
     *
     * @return array<int, array{key: string, name: string, description: string, starter: bool, flow: array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}}>
     */
    public function for(WhatsAppAccount $account): array
    {
        $templates = WhatsAppTemplate::withoutGlobalScopes()->where('whatsapp_account_id', $account->id)->orderBy('id')->get();

        $recipes = array_map(fn (array $r): array => [
            'key' => $r[0],
            'name' => $r[1],
            'description' => $r[2],
            'starter' => $r[3],
            'flow' => $this->flow(is_string($r[4]) ? ['trigger' => $r[4]] : $r[4], $r[5], $templates),
        ], $this->catalogue());

        // The ones to switch on first come first.
        return [...array_filter($recipes, fn (array $r): bool => $r['starter']), ...array_filter($recipes, fn (array $r): bool => ! $r['starter'])];
    }

    /**
     * key, name, description, to switch on first, trigger, steps.
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: bool, 4: string|array<string, mixed>, 5: array<int, array<string, mixed>>}>
     */
    private function catalogue(): array
    {
        $noReply = ['field' => 'customer_replied', 'op' => 'is', 'value' => 'no'];
        $open = ['field' => 'confirmation_status', 'op' => 'in', 'value' => array_map(fn (OrderConfirmationStatus $s): string => $s->value, OrderConfirmationStatus::awaitingOutcome())];
        $blacklisted = ['field' => 'is_blacklisted', 'op' => 'is', 'value' => 'yes'];
        $refused = ['field' => 'refused_orders', 'op' => 'gte', 'value' => 1];
        $flag = ['action' => 'flag_agent'];
        $alert = ['action' => 'alert_team'];

        return [
            // Confirmation
            ['order_received', 'Ask to confirm the order', 'Sends the order summary with Confirm, Edit and Cancel buttons as soon as the order arrives. Risky customers go to an agent instead.', true, 'order_created', [
                $this->when([[$blacklisted], [$refused]], [['action' => 'require_call', 'mode' => 'first']], [$this->send('order_confirmation')]),
            ]],
            ['confirmation_reminder', 'Remind customers who did not reply', 'One reminder after 3 hours without an answer. After that the order stays in the agents\' queue.', true, 'order_created', [
                $this->wait(3, 'hours'), $this->when([[$noReply]], [$this->send('confirmation_reminder')]),
            ]],
            ['no_answer_followup', 'Write after 2 unanswered calls', 'Offers to confirm, to be called later or to cancel, without waiting for the next call.', true, 'no_answer', [
                $this->when([[['field' => 'call_attempts', 'op' => 'gte', 'value' => 2], ['field' => 'call_attempts', 'op' => 'lte', 'value' => 2]]], [$this->send('no_answer_followup')]),
            ]],
            ['order_confirmed', 'Thank the customer who confirmed', 'Says the order is being prepared and how much cash to have ready.', false, 'order_confirmed', [$this->send('order_confirmed')]],
            ['address_incomplete', 'Ask for a missing address', 'When the city or the address is missing, asks for it and hands the order to an agent.', false, 'order_created', [
                $this->when([[['field' => 'address_complete', 'op' => 'is', 'value' => 'no']]], [$flag, $this->send('address_request')]),
            ]],
            ['silent_orders', 'Hand silent orders to an agent', 'After 6 hours without a reply, the order moves to the top of the queue.', false, 'order_created', [
                $this->wait(6, 'hours'), $this->when([[$noReply]], [$flag]),
            ]],
            ['evening', 'Write in the evening after a missed call', 'Some customers only answer after work: send the confirmation at 19:00 if they have not replied.', false, 'no_answer', [
                ['wait' => ['mode' => 'at_time', 'time' => '19:00']], $this->when([[$noReply]], [$this->send('confirmation_reminder')]),
            ]],

            // Delivery
            ['order_shipped', 'Announce that the parcel has left', 'Gives the courier and the tracking number.', false, 'shipment_created', [$this->send('order_shipped')]],
            ['out_for_delivery', 'Announce the delivery', 'Tells the customer the parcel arrives today and the amount to prepare, with a button to postpone.', true, 'out_for_delivery', [$this->send('delivery_today')]],
            ['delivery_failed', 'Rescue a missed delivery', 'When the courier could not deliver, offers tomorrow, another day or cancelling, and alerts your team.', true, 'delivery_failed', [$alert, $this->send('delivery_failed')]],
            ['delivery_delayed', 'Apologise for a slow parcel', 'When a parcel has not moved for 3 days, 5 days after shipping, apologises and alerts your team.', false, 'shipment_created', [
                $this->wait(5, 'days'), $this->when([[['field' => 'days_without_update', 'op' => 'gte', 'value' => 3]]], [$alert, $this->send('delivery_delayed')]),
            ]],
            ['order_refused', 'Ask why a parcel was refused', 'The answer is kept as a label on the order.', false, 'returned', [$this->send('order_refused')]],

            // After delivery
            ['order_delivered', 'Thank the customer after delivery', 'With an "I have a problem" button, so complaints reach you first.', true, 'delivered', [$this->send('order_delivered')]],
            ['review_request', 'Ask for an opinion', 'Three days after delivery. Unhappy customers are sent to your team.', false, 'delivered', [$this->wait(3, 'days'), $this->send('review_request')]],
            ['cross_sell', 'Suggest other products', 'Eight days after delivery, with a link to your shop.', false, 'delivered', [$this->wait(8, 'days'), $this->send('cross_sell')]],
            ['reorder_reminder', 'Remind to order again', 'For products that run out, such as cosmetics: 30 days after delivery.', false, 'delivered', [$this->wait(30, 'days'), $this->send('reorder_reminder')]],

            // Protection
            ['risky_customer', 'Call risky customers first', 'Blacklisted, or already refused a parcel: no automatic confirmation, an agent must call.', true, 'order_created', [
                $this->when([[$blacklisted], [$refused]], [['action' => 'require_call', 'mode' => 'first']]),
            ]],
            ['high_value_order', 'Always call big orders', 'From 1000 DH, an agent must call even if the customer taps Confirm. Change the amount to suit you.', false, 'order_created', [
                $this->when([[['field' => 'total_amount', 'op' => 'gte', 'value' => self::TOTAL_TO_CALL]]], [['action' => 'require_call', 'mode' => 'confirm']]),
            ]],
            ['returning_customer', 'Welcome loyal customers back', 'Customers who already received an order are labelled VIP and get a shorter, warmer confirmation.', false, 'order_created', [
                $this->when([[['field' => 'delivered_orders', 'op' => 'gte', 'value' => 1], ['field' => 'refused_orders', 'op' => 'lte', 'value' => 0], ['field' => 'is_blacklisted', 'op' => 'is', 'value' => 'no']]], [
                    ['action' => 'tag_order', 'tag' => 'VIP'], $this->send('vip_confirmation'),
                ]),
            ]],

            // When a message comes
            ['where_is_my_order', 'Answer "where is my order?"', 'Replies with the status of the order and its tracking number.', true, $this->wrote(['où est ma commande', 'où en est ma commande', 'suivi', 'fin wslat', 'fin wslat commande', 'وين الطلب', 'فين وصلات', 'فين الطلبية']), [
                $this->reply('Bonjour {{customer_name}}, votre commande {{order_reference}} : {{delivery_status}}. {{tracking}}', 'Bonjour, nous ne trouvons pas de commande avec ce numéro. Avec quel numéro avez-vous commandé ?'),
            ]],
            ['confirm_by_text', 'Confirm by text', 'A customer who types "oui" or "wakha" is asked to confirm with a button.', true, $this->wrote(['oui', 'ok', 'wakha', 'waxa', 'ouakha', 'نعم', 'واخا', 'اه'], 'exact'), [
                $this->when([[$open]], [$this->ask('Confirmez-vous la commande {{order_reference}} : {{product}}, {{total}} ?', ['Confirmer' => 'confirm', 'Modifier' => 'edit', 'Annuler' => 'cancel'])]),
            ]],
            ['cancel_by_text', 'Cancel by text', 'Shows the cancel reasons and alerts your team.', false, $this->wrote(['annuler', 'annulation', 'lghi', 'bghit nlghi', 'ما بقيتش باغي', 'لغي', 'إلغاء']), [
                $this->when([[$open]], [['action' => 'cancel_reasons'], $alert]),
            ]],
            ['change_request', 'Hand change requests to an agent', 'A customer who wants another size, colour or address: the order is marked "Edit requested" and goes to the top of the queue.', false, $this->wrote(['taille', 'couleur', 'adresse', 'changer', 'modifier', 'nbdel', 'bghit nbdel', 'بدل', 'نبدل', 'تغيير']), [
                $this->when([[$open]], [['action' => 'flag_edit'], $this->reply('Bien reçu {{customer_name}}. Écrivez ici ce que vous voulez changer, un conseiller vous appelle.')]),
            ]],
            ['location_received', 'Save the location', 'A location sent by the customer is saved on the order, and they are thanked.', false, $this->on('location'), [
                $this->reply('Merci, nous avons bien reçu votre position pour la commande {{order_reference}}.', 'Merci pour votre position. Quel est votre numéro de commande ?'),
            ]],
            ['new_contact_welcome', 'Welcome a new contact', 'First message from someone with no open order: products, order tracking, or an agent.', true, $this->on('first'), [
                $this->ask('Bonjour et bienvenue chez {{store_name}} ! Comment pouvons-nous vous aider ?', ['Voir les produits' => 'products', 'Suivre ma commande' => 'track', 'Parler à un agent' => 'agent']),
            ]],
            ['price_question', 'Answer price questions', 'Sends your shop link and alerts your team. Add your prices to the text if you want.', false, $this->wrote(['prix', 'combien', 'chhal', 'ch7al', 'taman', 'بشحال', 'شحال', 'ثمن']), [
                $this->reply("Bonjour ! Quel produit vous intéresse ? Un conseiller vous donne le prix ici.\n{{shop_link}}"), $alert,
            ]],
            ['delivery_question', 'Answer delivery questions', 'Asks for the city and alerts your team. Add your fees and times to the text if you want.', false, $this->wrote(['livraison', 'livrer', 'livrez', 'tawsil', 'توصيل']), [
                $this->reply('Bonjour ! Vous payez à la livraison. Dans quelle ville êtes-vous ? Un conseiller vous confirme les frais et le délai.'), $alert,
            ]],
            ['talk_to_human', 'Let customers ask for a person', 'The bot stops answering this customer until you mark the request as done, or for 24 hours.', true, $this->wrote(['agent', 'conseiller', 'appel', 'appelez moi', 'rappelez moi', '3ayto liya', 'عيطو ليا', 'عيطوا ليا']), [
                ['action' => 'stop_bot'], $flag, $this->reply('Bien sûr. Un conseiller va vous répondre ici ou vous appeler.'),
            ]],
            ['complaint_received', 'Take care of complaints', 'Asks for a photo, labels the order "Complaint" and alerts your team.', false, $this->wrote(['mkhasser', 'mkhasra', 'cassé', 'cassée', 'abîmé', 'retour', 'remboursement', 'problème', 'مشكل', 'مخسر', 'مكسور']), [
                ['action' => 'tag_order', 'tag' => 'Complaint'], $alert, $this->reply('Nous sommes désolés. Envoyez-nous une photo et quelques mots sur le problème : un conseiller vous répond rapidement.'),
            ]],
            ['voice_or_image_received', 'Send voice notes and photos to an agent', 'Keywords cannot read them, so a person does.', false, $this->on('media'), [
                $alert, $this->reply('Bien reçu, merci. Un conseiller regarde votre message et vous répond.'),
            ]],
            ['outside_hours', 'Answer outside opening hours', 'Works during the quiet hours you set on the Automations page.', false, $this->on('closed'), [
                $this->reply('Bonjour, nous avons bien reçu votre message. Nous vous répondrons à partir de {{opening_time}}.'), $alert,
            ]],
            ['customer_question', 'Alert the agent about a question', 'Any other message from a customer with an open order alerts the agent of that order.', false, $this->on('any'), [
                $this->when([[$open]], [$alert]),
            ]],
        ];
    }

    /**
     * @param  array<int, string>  $keywords
     * @return array<string, mixed>
     */
    private function wrote(array $keywords, string $match = 'contains'): array
    {
        return ['trigger' => WhatsAppAutomationTrigger::MESSAGE_RECEIVED->value, 'match' => $match, 'keywords' => $keywords];
    }

    /** @return array<string, mixed> */
    private function on(string $kind): array
    {
        return $this->wrote([], $kind);
    }

    /** @return array<string, mixed> */
    private function send(string $template): array
    {
        return ['action' => 'send_template', 'template' => $template];
    }

    /** @return array<string, mixed> */
    private function reply(string $text, string $withoutOrder = ''): array
    {
        return ['action' => 'send_text', 'text' => $text, 'text_without_order' => $withoutOrder];
    }

    /**
     * @param  array<string, string>  $buttons  text → payload
     * @return array<string, mixed>
     */
    private function ask(string $text, array $buttons): array
    {
        return ['action' => 'send_buttons', 'text' => $text, 'text_without_order' => '', 'buttons' => array_map(
            fn (string $label, string $payload): array => ['text' => $label, 'payload' => $payload],
            array_keys($buttons),
            array_values($buttons),
        )];
    }

    /** @return array<string, mixed> */
    private function wait(int $amount, string $unit): array
    {
        return ['wait' => ['mode' => 'delay', 'amount' => $amount, 'unit' => $unit]];
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $groups
     * @param  array<int, array<string, mixed>>  $yes
     * @param  array<int, array<string, mixed>>  $no
     * @return array<string, mixed>
     */
    private function when(array $groups, array $yes, array $no = []): array
    {
        return ['if' => $groups, 'yes' => $yes, 'no' => $no];
    }

    /**
     * The graph those steps draw.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<int, array<string, mixed>>  $steps
     * @param  Collection<int, WhatsAppTemplate>  $templates
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}
     */
    private function flow(array $trigger, array $steps, Collection $templates): array
    {
        $flow = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'data' => $trigger]], 'edges' => []];

        $add = function (array $steps, string $from, ?string $branch) use (&$add, &$flow, $templates): void {
            foreach ($steps as $step) {
                $id = 'step-'.count($flow['nodes']);

                [$type, $data] = match (true) {
                    isset($step['if']) => ['condition', ['groups' => $step['if']]],
                    isset($step['wait']) => ['delay', $step['wait']],
                    $step['action'] === 'send_template' => ['action', ['action' => 'send_template', 'template_id' => $this->template($templates, $step['template'])]],
                    default => ['action', $step],
                };

                $flow['nodes'][] = ['id' => $id, 'type' => $type, 'data' => $data];
                $flow['edges'][] = ['id' => "e-{$from}".($branch ? "-{$branch}" : ''), 'source' => $from, 'target' => $id, 'sourceHandle' => $branch];

                if ($type === 'condition') {
                    $add($step['yes'], $id, 'true');
                    $add($step['no'], $id, 'false');

                    return;
                }

                [$from, $branch] = [$id, null];
            }
        };

        $add($steps, 'trigger', null);

        return $flow;
    }

    /**
     * The number's template of that name, an approved one first.
     *
     * @param  Collection<int, WhatsAppTemplate>  $templates
     */
    private function template(Collection $templates, string $name): ?int
    {
        $named = $templates->where('name', $name);

        return ($named->first(fn (WhatsAppTemplate $t): bool => $t->isApproved()) ?? $named->first())?->id;
    }
}
