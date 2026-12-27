<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderCancelReason;
use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateStatus;
use App\Events\WhatsApp\WhatsAppInboundReceived;
use App\Events\WhatsApp\WhatsAppMessageStatusChanged;
use App\Events\WhatsApp\WhatsAppTemplateReviewed;
use App\Jobs\WhatsApp\AnswerWhatsAppMessageJob;
use App\Models\CustomerOptout;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use App\Services\Operations\Orders\OrderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the platform webhook delivers (PRD 13.5, 13.9): message statuses,
 * the customer's button taps, list choices and free text, and template
 * reviews. Bot-driven status changes go through OrderService like an
 * agent's, with no actor, so stats, commissions and the audit trail
 * behave the same; the status event's note says the customer did it.
 */
class WhatsAppInboundHandler
{
    public const NOTE_CUSTOMER = 'Customer via WhatsApp';

    /** Prefix of the list rows the cancel-reason picker offers. */
    private const CANCEL_PREFIX = 'cancel_reason:';

    /** Meta's error when the customer turned the business's offers off in WhatsApp. */
    private const META_OPTED_OUT = 131050;

    /** How long a reply that quotes nothing still counts for a campaign. */
    private const CAMPAIGN_REPLY_DAYS = 7;

    public function __construct(
        private readonly OrderService $orders,
        private readonly WhatsAppMessenger $messenger,
        private readonly WhatsAppOptoutService $optouts,
        private readonly WhatsAppKeywordMatcher $keywords,
    ) {}

    /**
     * One `value` object from a webhook entry's changes.
     *
     * @param  array<string, mixed>  $value
     */
    public function handleValue(WhatsAppAccount $account, array $value): void
    {
        foreach ($value['statuses'] ?? [] as $status) {
            $this->handleStatus($status);
        }

        foreach ($value['messages'] ?? [] as $message) {
            $this->handleMessage($account, $message);
        }
    }

    /**
     * @param  array<string, mixed>  $status
     */
    public function handleStatus(array $status): void
    {
        $metaId = (string) ($status['id'] ?? '');
        $message = $metaId === '' ? null : WhatsAppMessage::withoutGlobalScopes()->where('meta_message_id', $metaId)->first();

        if ($message === null) {
            return;
        }

        $to = match ((string) ($status['status'] ?? '')) {
            'sent' => WhatsAppMessageStatus::SENT,
            'delivered' => WhatsAppMessageStatus::DELIVERED,
            'read' => WhatsAppMessageStatus::READ,
            'failed' => WhatsAppMessageStatus::FAILED,
            default => null,
        };

        if ($to === null) {
            return;
        }

        $from = $message->status;
        $at = isset($status['timestamp']) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();

        $attributes = ['conversation_id' => $status['conversation']['id'] ?? $message->conversation_id];

        if ($to === WhatsAppMessageStatus::FAILED) {
            $errors = $status['errors'][0] ?? [];
            $attributes['error'] = mb_substr(trim(($errors['title'] ?? 'Failed').' '.($errors['error_data']['details'] ?? '')), 0, 500);
            $attributes['status'] = $to;

            if ((int) ($errors['code'] ?? 0) === self::META_OPTED_OUT) {
                $this->optouts->record($message->business_id, $message->customer_phone, CustomerOptout::SOURCE_META);
                WhatsAppCampaignRecipient::withoutGlobalScopes()->where('message_id', $message->id)->update(['opted_out_at' => $at]);
            }
        } elseif ($to->rank() > $from->rank() && $from !== WhatsAppMessageStatus::FAILED) {
            $attributes['status'] = $to;
        }

        match ($to) {
            WhatsAppMessageStatus::DELIVERED => $attributes['delivered_at'] = $message->delivered_at ?? $at,
            WhatsAppMessageStatus::READ => $attributes['read_at'] = $message->read_at ?? $at,
            default => null,
        };

        $message->forceFill($attributes)->save();

        if (($attributes['status'] ?? null) !== null && $attributes['status'] !== $from) {
            WhatsAppMessageStatusChanged::dispatch($message, $from, $to);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleMessage(WhatsAppAccount $account, array $payload): void
    {
        $metaId = (string) ($payload['id'] ?? '');

        // Meta retries until it gets a 200; a repeat delivery must not act twice.
        if ($metaId === '' || WhatsAppMessage::withoutGlobalScopes()->where('meta_message_id', $metaId)->exists()) {
            return;
        }

        $phone = (string) ($payload['from'] ?? '');
        $replyTo = $payload['context']['id'] ?? null;
        [$type, $body, $buttonPayload] = $this->describe($payload);

        $parent = $replyTo ? WhatsAppMessage::withoutGlobalScopes()->where('meta_message_id', $replyTo)->first() : null;
        $order = $parent?->order_id ? Order::withoutGlobalScopes()->find($parent->order_id) : null;
        // An answer to a campaign is not about an order, even when one is open.
        $order ??= $parent?->campaign_id ? null : $this->latestOpenOrder($account, $phone);
        $recipient = $this->campaignRecipient($account, $phone, $parent);

        $message = WhatsAppMessage::withoutGlobalScopes()->create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'order_id' => $order?->id,
            'template_id' => $parent?->template_id,
            'campaign_id' => $recipient?->campaign_id,
            'direction' => WhatsAppMessage::INBOUND,
            'customer_phone' => $phone,
            'customer_phone_hash' => $order->customer_phone_hash ?? WhatsAppOptoutService::hash($phone),
            'type' => $type,
            'body' => $body,
            'button_payload' => $buttonPayload,
            'meta_message_id' => $metaId,
            'reply_to_meta_message_id' => $replyTo,
            'status' => WhatsAppMessageStatus::RECEIVED,
        ]);

        $this->markRead($account, $metaId);

        $templateId = $parent->template_id ?? $recipient?->message()->withoutGlobalScopes()->value('template_id');
        $language = $templateId
            ? (WhatsAppTemplate::withoutGlobalScopes()->whereKey($templateId)->value('language') ?? 'fr')
            : 'fr';

        $this->recordCampaignReply($recipient, $message);

        if (in_array($type, ['text', 'button'], true) && $this->optouts->isStop($body)) {
            $this->optOut($account, $recipient, $phone, $language);
        } elseif ($type === 'text') {
            $this->answerKeyword($account, $message, isset($payload['timestamp']) ? (int) $payload['timestamp'] : null);
        }

        if ($order !== null && $buttonPayload !== null) {
            $this->act($account, $order, $buttonPayload, $phone, $language);
        }

        WhatsAppInboundReceived::dispatch($message);
    }

    /**
     * Start the keyword automation this text asks for, if any (PRD 13.6).
     */
    private function answerKeyword(WhatsAppAccount $account, WhatsAppMessage $message, ?int $writtenAt): void
    {
        // Meta delivers late after an outage: past 24 hours a free text is
        // refused, and the customer has long moved on.
        if (! config('services.whatsapp.enabled', true) || ($writtenAt !== null && $writtenAt < now()->subDay()->getTimestamp())) {
            return;
        }

        $match = $this->keywords->find($account, (string) $message->body);

        if ($match !== null) {
            AnswerWhatsAppMessageJob::dispatchAfterResponse($match['automation']->id, $message->id, $match['keyword']);
        }
    }

    /**
     * The campaign this message answers: the one it quotes, or, when it
     * quotes nothing, the one that was our last message to this phone.
     */
    private function campaignRecipient(WhatsAppAccount $account, string $phone, ?WhatsAppMessage $parent): ?WhatsAppCampaignRecipient
    {
        $source = $parent ?? WhatsAppMessage::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->where('customer_phone_hash', WhatsAppOptoutService::hash($phone))
            ->where('direction', WhatsAppMessage::OUTBOUND)
            ->where('created_at', '>', now()->subDays(self::CAMPAIGN_REPLY_DAYS))
            ->latest('id')
            ->first();

        return $source?->campaign_id
            ? WhatsAppCampaignRecipient::withoutGlobalScopes()->where('message_id', $source->id)->first()
            : null;
    }

    /** The first reply and the first button tapped are the ones kept. */
    private function recordCampaignReply(?WhatsAppCampaignRecipient $recipient, WhatsAppMessage $message): void
    {
        if ($recipient === null) {
            return;
        }

        $recipient->forceFill([
            'replied_at' => $recipient->replied_at ?? now(),
            'reply_message_id' => $recipient->reply_message_id ?? $message->id,
            'clicked_button' => $recipient->clicked_button ?? ($message->type === 'button' && $message->body !== null ? mb_substr($message->body, 0, 64) : null),
        ])->save();
    }

    /**
     * No more campaigns for this phone (PRD 13.7). Said back once, so the
     * customer knows order messages continue.
     */
    private function optOut(WhatsAppAccount $account, ?WhatsAppCampaignRecipient $recipient, string $phone, string $language): void
    {
        $recipient?->forceFill(['opted_out_at' => $recipient->opted_out_at ?? now()])->save();

        if ($this->optouts->record($account->business_id, $phone, CustomerOptout::SOURCE_REPLY)) {
            $this->messenger->sendText($account, null, $phone, $this->text('opted_out', $language));
        }
    }

    /**
     * Template-status update from the `message_template_status_update` field.
     *
     * @param  array<string, mixed>  $value
     */
    public function handleTemplateUpdate(WhatsAppAccount $account, array $value): void
    {
        $metaId = (string) ($value['message_template_id'] ?? '');
        $template = $metaId === '' ? null : WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->where('meta_template_id', $metaId)
            ->first();

        if ($template === null && isset($value['message_template_name'])) {
            $template = WhatsAppTemplate::withoutGlobalScopes()
                ->where('whatsapp_account_id', $account->id)
                ->where('name', (string) $value['message_template_name'])
                ->when(isset($value['message_template_language']), fn ($q) => $q->where('language', (string) $value['message_template_language']))
                ->first();
        }

        if ($template === null) {
            return;
        }

        $status = WhatsAppTemplateStatus::fromMeta((string) ($value['event'] ?? 'PENDING'));

        $template->forceFill([
            'meta_template_id' => $template->meta_template_id ?? ($metaId !== '' ? $metaId : null),
            'status' => $status,
            'rejection_reason' => $status === WhatsAppTemplateStatus::REJECTED
                ? mb_substr((string) ($value['reason'] ?? $value['other_info']['description'] ?? 'Rejected by Meta'), 0, 1000)
                : null,
            'reviewed_at' => now(),
        ])->save();

        WhatsAppTemplateReviewed::dispatch($template);
    }

    /**
     * The customer's answer, acted on (PRD 13.5 step 2).
     */
    private function act(WhatsAppAccount $account, Order $order, string $payload, string $phone, string $language): void
    {
        $awaiting = in_array($order->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true);

        if (str_starts_with($payload, self::CANCEL_PREFIX)) {
            $reason = OrderCancelReason::tryFrom(substr($payload, strlen(self::CANCEL_PREFIX))) ?? OrderCancelReason::CLIENT_CHANGED_MIND;

            if ($awaiting) {
                $this->orders->updateStatus($order, null, OrderConfirmationStatus::CANCELLED, $reason, self::NOTE_CUSTOMER);
                $this->annotate($order);
            }

            $this->messenger->sendText($account, $order, $phone, $this->text('cancelled', $language));

            return;
        }

        switch ($payload) {
            case WhatsAppTemplate::BUTTON_CONFIRM:
                if ($awaiting) {
                    $this->orders->updateStatus($order, null, OrderConfirmationStatus::CONFIRMED);
                    $this->annotate($order);
                    $this->thankYou($account, $order);
                } else {
                    $this->messenger->sendText($account, $order, $phone, $this->text('already_handled', $language));
                }
                break;

            case WhatsAppTemplate::BUTTON_CANCEL:
                if (! $awaiting) {
                    $this->messenger->sendText($account, $order, $phone, $this->text('already_handled', $language));
                    break;
                }

                $this->messenger->sendList(
                    $account,
                    $order,
                    $phone,
                    $this->text('cancel_prompt', $language),
                    $this->text('cancel_button', $language),
                    array_map(fn (OrderCancelReason $r): array => [
                        'id' => self::CANCEL_PREFIX.$r->value,
                        'title' => $this->reasonTitle($r, $language),
                    ], [
                        OrderCancelReason::CLIENT_CHANGED_MIND,
                        OrderCancelReason::PRICE_TOO_HIGH,
                        OrderCancelReason::FOUND_CHEAPER,
                        OrderCancelReason::DUPLICATE_ORDER,
                        OrderCancelReason::OTHER,
                    ]),
                );
                break;

            case WhatsAppTemplate::BUTTON_EDIT:
                // The bot never edits orders: the order jumps to the top of
                // the queue for a human (PRD 13.5), and the customer is told
                // someone will call.
                if ($awaiting) {
                    $order->forceFill(['whatsapp_edit_requested' => true])->save();
                }

                $this->messenger->sendText($account, $order, $phone, $this->text('edit_ack', $language));
                break;
        }
    }

    /**
     * Mark the status event the bot just wrote as the customer's doing.
     */
    private function annotate(Order $order): void
    {
        OrderStatusEvent::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereNull('changed_by_user_id')
            ->latest('id')
            ->limit(1)
            ->update(['note' => self::NOTE_CUSTOMER]);
    }

    private function thankYou(WhatsAppAccount $account, Order $order): void
    {
        if (! $account->thank_you_template_id) {
            return;
        }

        $template = WhatsAppTemplate::withoutGlobalScopes()->whereKey($account->thank_you_template_id)->first();

        if ($template?->isApproved()) {
            $this->messenger->sendTemplate($account, $template, $order);
        }
    }

    /**
     * The customer's most recent order that still awaits an outcome, by
     * phone hash: the sender comes as 2126…, stored numbers as 06…, so
     * both spellings are tried.
     */
    private function latestOpenOrder(WhatsAppAccount $account, string $phone): ?Order
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        $candidates = array_unique(array_filter([
            $phone,
            $digits,
            '+'.$digits,
            str_starts_with($digits, '212') ? '0'.substr($digits, 3) : null,
        ]));

        return Order::withoutGlobalScopes()
            ->where('business_id', $account->business_id)
            ->whereIn('customer_phone_hash', array_map(fn (string $p): string => hash('sha256', $p), $candidates))
            ->whereIn('confirmation_status', OrderConfirmationStatus::awaitingOutcome())
            ->latest('ordered_at')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function describe(array $payload): array
    {
        $type = (string) ($payload['type'] ?? 'unknown');

        return match ($type) {
            'text' => ['text', mb_substr((string) ($payload['text']['body'] ?? ''), 0, 4000), null],
            'button' => ['button', $payload['button']['text'] ?? null, $payload['button']['payload'] ?? null],
            'interactive' => match ($payload['interactive']['type'] ?? null) {
                'button_reply' => ['button', $payload['interactive']['button_reply']['title'] ?? null, $payload['interactive']['button_reply']['id'] ?? null],
                'list_reply' => ['list', $payload['interactive']['list_reply']['title'] ?? null, $payload['interactive']['list_reply']['id'] ?? null],
                default => ['interactive', null, null],
            },
            default => [$type, $payload[$type]['caption'] ?? null, null],
        };
    }

    private function markRead(WhatsAppAccount $account, string $metaId): void
    {
        try {
            WhatsAppCloudClient::forToken($account->access_token)->markRead($account->phone_number_id, $metaId);
        } catch (Throwable $e) {
            Log::debug('WhatsApp mark-read failed: '.get_class($e));
        }
    }

    private function text(string $key, string $language): string
    {
        $texts = [
            'fr' => [
                'cancel_prompt' => 'Nous sommes désolés. Pouvez-vous nous dire pourquoi vous annulez ?',
                'cancel_button' => 'Choisir une raison',
                'cancelled' => 'Votre commande a été annulée. Merci de nous avoir prévenus.',
                'edit_ack' => 'Bien reçu. Un conseiller vous appellera très vite pour modifier votre commande.',
                'opted_out' => "C'est noté, vous ne recevrez plus nos offres. Les messages sur vos commandes continuent.",
                'already_handled' => 'Cette commande a déjà été traitée. Un conseiller reste à votre disposition.',
            ],
            'ar' => [
                'cancel_prompt' => 'نأسف لذلك. هل يمكنك إخبارنا بسبب الإلغاء؟',
                'cancel_button' => 'اختر السبب',
                'cancelled' => 'تم إلغاء طلبك. شكراً لإخبارنا.',
                'edit_ack' => 'تم الاستلام. سيتصل بك أحد مستشارينا قريباً لتعديل طلبك.',
                'opted_out' => 'تم التسجيل، لن تصلك عروضنا بعد الآن. ستستمر الرسائل الخاصة بطلباتك.',
                'already_handled' => 'تمت معالجة هذا الطلب مسبقاً. مستشارونا في خدمتك.',
            ],
            'en' => [
                'cancel_prompt' => 'Sorry to hear that. Could you tell us why you are cancelling?',
                'cancel_button' => 'Choose a reason',
                'cancelled' => 'Your order has been cancelled. Thank you for letting us know.',
                'edit_ack' => 'Got it. An agent will call you shortly to update your order.',
                'opted_out' => 'Noted, you will not receive our offers anymore. Messages about your orders continue.',
                'already_handled' => 'This order has already been handled. Our team remains available.',
            ],
        ];

        $lang = isset($texts[$language]) ? $language : (str_starts_with($language, 'ar') ? 'ar' : (str_starts_with($language, 'en') ? 'en' : 'fr'));

        return $texts[$lang][$key];
    }

    private function reasonTitle(OrderCancelReason $reason, string $language): string
    {
        $titles = [
            'fr' => [
                'client_changed_mind' => "J'ai changé d'avis",
                'price_too_high' => 'Prix trop élevé',
                'found_cheaper' => 'Trouvé moins cher ailleurs',
                'duplicate_order' => 'Commande en double',
                'other' => 'Autre raison',
            ],
            'ar' => [
                'client_changed_mind' => 'غيرت رأيي',
                'price_too_high' => 'الثمن مرتفع',
                'found_cheaper' => 'وجدت أرخص',
                'duplicate_order' => 'طلب مكرر',
                'other' => 'سبب آخر',
            ],
            'en' => [
                'client_changed_mind' => 'I changed my mind',
                'price_too_high' => 'Price too high',
                'found_cheaper' => 'Found it cheaper',
                'duplicate_order' => 'Duplicate order',
                'other' => 'Other reason',
            ],
        ];

        $lang = isset($titles[$language]) ? $language : 'fr';

        return $titles[$lang][$reason->value] ?? $reason->value;
    }
}
