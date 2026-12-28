<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateStatus;
use App\Events\WhatsApp\WhatsAppInboundReceived;
use App\Events\WhatsApp\WhatsAppMessageStatusChanged;
use App\Events\WhatsApp\WhatsAppTemplateReviewed;
use App\Jobs\WhatsApp\AnswerWhatsAppMessageJob;
use App\Jobs\WhatsApp\FetchWhatsAppMediaJob;
use App\Models\CustomerOptout;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppChat;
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

    /** Meta's error when the customer turned the business's offers off in WhatsApp. */
    private const META_OPTED_OUT = 131050;

    /** How long a reply that quotes nothing still counts for a campaign. */
    private const CAMPAIGN_REPLY_DAYS = 7;

    public function __construct(
        private readonly OrderService $orders,
        private readonly WhatsAppMessenger $messenger,
        private readonly WhatsAppOptoutService $optouts,
        private readonly WhatsAppKeywordMatcher $keywords,
        private readonly WhatsAppCancelReasons $cancelReasons,
        private readonly WhatsAppButtonActions $buttons,
        private readonly WhatsAppAlertService $alerts,
        private readonly WhatsAppClock $clock,
        private readonly WhatsAppChats $chats,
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

        $names = array_column($value['contacts'] ?? [], 'profile', 'wa_id');

        foreach ($value['messages'] ?? [] as $message) {
            $name = $names[$message['from'] ?? '']['name'] ?? null;
            $this->handleMessage($account, $message, is_string($name) ? $name : null);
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

        $attributes = [
            'conversation_id' => $status['conversation']['id'] ?? $message->conversation_id,
            ...$this->billing($status['pricing'] ?? null),
        ];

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
     * How Meta priced the message: told once, with the delivered or the
     * read status. Anything but "regular" is free.
     *
     * @return array{billing_category?: string, billed?: bool}
     */
    private function billing(mixed $pricing): array
    {
        if (! is_array($pricing) || ! isset($pricing['category'])) {
            return [];
        }

        return [
            'billing_category' => match ($pricing['category']) {
                'marketing', 'marketing_lite' => 'marketing',
                'service', 'referral_conversion' => 'service',
                default => 'utility',
            },
            'billed' => isset($pricing['type']) ? $pricing['type'] === 'regular' : (bool) ($pricing['billable'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleMessage(WhatsAppAccount $account, array $payload, ?string $name = null): void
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

        $isFirst = $order === null && ! WhatsAppMessage::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->where('customer_phone_hash', WhatsAppOptoutService::hash($phone))
            ->exists();

        $chat = $this->chats->for($account, $phone);
        $writtenAt = isset($payload['timestamp']) ? (int) $payload['timestamp'] : null;

        $message = WhatsAppMessage::withoutGlobalScopes()->create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'chat_id' => $chat->id,
            'order_id' => $order?->id,
            'template_id' => $parent?->template_id,
            'campaign_id' => $recipient?->campaign_id,
            'direction' => WhatsAppMessage::INBOUND,
            'customer_phone' => $phone,
            'customer_phone_hash' => $order->customer_phone_hash ?? WhatsAppOptoutService::hash($phone),
            'type' => $type,
            'body' => $body,
            ...$this->media($payload),
            'button_payload' => $buttonPayload,
            'meta_message_id' => $metaId,
            'reply_to_meta_message_id' => $replyTo,
            'status' => WhatsAppMessageStatus::RECEIVED,
        ]);

        $this->chats->received($chat, $message, $writtenAt !== null ? Carbon::createFromTimestamp($writtenAt) : null, $name);

        $this->markRead($account, $metaId);

        $templateId = $parent->template_id ?? $recipient?->message()->withoutGlobalScopes()->value('template_id');
        $language = $templateId
            ? (WhatsAppTemplate::withoutGlobalScopes()->whereKey($templateId)->value('language') ?? 'fr')
            : 'fr';

        $this->recordCampaignReply($recipient, $message);

        if (in_array($type, ['text', 'button'], true) && $this->optouts->isStop($body)) {
            $this->optOut($account, $recipient, $phone, $language);
        } elseif ($buttonPayload === null) {
            $this->saveLocation($account, $order, $payload, $phone);
            $this->answerMessage($account, $chat, $message, $writtenAt, $isFirst);
        }

        if ($buttonPayload !== null) {
            if ($order !== null) {
                $this->act($account, $order, $buttonPayload, $phone, $language);
            }

            $this->buttons->handle($account, $order, $buttonPayload, $phone, $language);
        }

        WhatsAppInboundReceived::dispatch($message);
        $this->fetchMedia($message);
    }

    /**
     * Where to deliver, kept on the order. Encrypted like an address, and
     * left out of the message log.
     *
     * @param  array<string, mixed>  $payload
     */
    private function saveLocation(WhatsAppAccount $account, ?Order $order, array $payload, string $phone): void
    {
        $latitude = $payload['location']['latitude'] ?? null;
        $longitude = $payload['location']['longitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return;
        }

        $order ??= Order::withoutGlobalScopes()
            ->where('business_id', $account->business_id)
            ->where('customer_phone_hash', WhatsAppOptoutService::hash($phone))
            ->where('is_test', false)
            ->whereNull('deleted_at')
            ->latest('ordered_at')
            ->latest('id')
            ->first();

        $order?->forceFill(['whatsapp_location' => ((float) $latitude).','.((float) $longitude)])->save();
    }

    /**
     * Start the automation this message asks for, if any (PRD 13.6).
     */
    private function answerMessage(WhatsAppAccount $account, WhatsAppChat $chat, WhatsAppMessage $message, ?int $writtenAt, bool $isFirst): void
    {
        // Meta delivers late after an outage: past 24 hours a free text is
        // refused, and the customer has long moved on.
        if (! config('services.whatsapp.enabled', true) || ($writtenAt !== null && $writtenAt < now()->subDay()->getTimestamp())) {
            return;
        }

        // A person is on it: the bot stays out.
        if ($chat->botPaused() || $this->alerts->isPaused($account->business_id, $message->customer_phone)) {
            return;
        }

        $kinds = array_keys(array_filter([
            'media' => in_array($message->type, ['image', 'audio', 'voice', 'video', 'document'], true),
            'location' => $message->type === 'location',
            'first' => $isFirst,
            'closed' => $this->clock->quietUntil($account) !== null,
            // A reaction or a sticker asks for nothing.
            'any' => $message->type === 'text',
        ]));

        if (! in_array($message->type, ['text', 'image', 'audio', 'voice', 'video', 'document', 'location'], true)) {
            return;
        }

        $match = $this->keywords->find($account, $message->type === 'text' ? (string) $message->body : '', $kinds);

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
            ...$template->verdict($status),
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

        if (str_starts_with($payload, WhatsAppCancelReasons::PREFIX)) {
            $reason = WhatsAppCancelReasons::reason($payload);

            if (! $awaiting) {
                $this->messenger->sendText($account, $order, $phone, $this->text('already_handled', $language));

                return;
            }

            if ($reason === null) {
                $why = substr($payload, strlen(WhatsAppCancelReasons::PREFIX));
                $order->addWhatsAppTag($why === WhatsAppCancelReasons::DELAY ? 'Wants to cancel: delay' : 'Wants to cancel: price');
                $order->forceFill(['whatsapp_agent_requested' => true])->save();
                $this->alerts->raise($account, $order, $phone, 'save_sale');
                $this->messenger->sendText($account, $order, $phone, $this->text('save_sale', $language));

                return;
            }

            $this->orders->updateStatus($order, null, OrderConfirmationStatus::CANCELLED, $reason, self::NOTE_CUSTOMER);
            $this->annotate($order);

            $this->messenger->sendText($account, $order, $phone, $this->text('cancelled', $language));

            return;
        }

        switch ($payload) {
            case WhatsAppTemplate::BUTTON_CONFIRM:
                if ($awaiting && $order->whatsapp_call_required !== null) {
                    // Big or risky: the tap counts, but an agent has the last word.
                    $order->forceFill(['whatsapp_agent_requested' => true])->save();
                    $this->messenger->sendText($account, $order, $phone, $this->text('call_first', $language));
                } elseif ($awaiting) {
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

                $this->cancelReasons->ask($account, $order, $phone, $language);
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
            'location' => ['location', null, null],
            'reaction' => ['reaction', $payload['reaction']['emoji'] ?? null, null],
            default => [$type, $payload[$type]['caption'] ?? null, null],
        };
    }

    /**
     * The file a message carries, to be copied from Meta by a job.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function media(array $payload): array
    {
        $type = (string) ($payload['type'] ?? '');
        $id = in_array($type, WhatsAppMediaStore::TYPES, true) ? ($payload[$type]['id'] ?? null) : null;

        if (! is_scalar($id) || (string) $id === '') {
            return [];
        }

        return array_filter([
            'media_id' => (string) $id,
            'media_state' => WhatsAppMessage::MEDIA_PENDING,
            'media_mime' => mb_substr((string) ($payload[$type]['mime_type'] ?? ''), 0, 100),
            'media_name' => mb_substr((string) ($payload[$type]['filename'] ?? ''), 0, 200),
        ]);
    }

    /** Last, and never in the way: the customer's answer matters more. */
    private function fetchMedia(WhatsAppMessage $message): void
    {
        if ($message->media_id === null) {
            return;
        }

        try {
            FetchWhatsAppMediaJob::dispatch($message->id);
        } catch (Throwable $e) {
            Log::warning("WhatsApp media of message #{$message->id} not fetched: ".get_class($e));
        }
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
                'cancelled' => 'Votre commande a été annulée. Merci de nous avoir prévenus.',
                'edit_ack' => 'Bien reçu. Écrivez ici ce que vous voulez changer : un conseiller vous appellera très vite.',
                'save_sale' => 'Merci pour votre réponse. Un conseiller vous appelle pour chercher une solution avant toute annulation.',
                'call_first' => 'Merci ! Un conseiller vous appelle rapidement pour finaliser votre commande.',
                'opted_out' => "C'est noté, vous ne recevrez plus nos offres. Les messages sur vos commandes continuent.",
                'already_handled' => 'Cette commande a déjà été traitée. Un conseiller reste à votre disposition.',
            ],
            'ar' => [
                'cancelled' => 'تم إلغاء طلبك. شكراً لإخبارنا.',
                'edit_ack' => 'تم الاستلام. اكتب هنا ما تريد تغييره وسيتصل بك أحد مستشارينا قريباً.',
                'save_sale' => 'شكراً على جوابك. سيتصل بك أحد مستشارينا لإيجاد حل قبل أي إلغاء.',
                'call_first' => 'شكراً! سيتصل بك أحد مستشارينا قريباً لإتمام طلبك.',
                'opted_out' => 'تم التسجيل، لن تصلك عروضنا بعد الآن. ستستمر الرسائل الخاصة بطلباتك.',
                'already_handled' => 'تمت معالجة هذا الطلب مسبقاً. مستشارونا في خدمتك.',
            ],
            'en' => [
                'cancelled' => 'Your order has been cancelled. Thank you for letting us know.',
                'edit_ack' => 'Got it. Write here what you want to change: an agent will call you shortly.',
                'save_sale' => 'Thank you for telling us. An agent will call you to find a solution before anything is cancelled.',
                'call_first' => 'Thank you! An agent will call you shortly to complete your order.',
                'opted_out' => 'Noted, you will not receive our offers anymore. Messages about your orders continue.',
                'already_handled' => 'This order has already been handled. Our team remains available.',
            ],
        ];

        return $texts[WhatsAppCancelReasons::language($language)][$key];
    }
}
