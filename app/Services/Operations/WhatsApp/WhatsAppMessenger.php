<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sends on behalf of a linked number and logs every message. A failed
 * send is kept with its error and status FAILED so the order's timeline
 * shows it, and the order simply stays on the agent path (PRD 13.5).
 */
class WhatsAppMessenger
{
    public function __construct(
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppChats $chats,
    ) {}

    /**
     * Whether this confirmation request is the first for a new order: the
     * auto-confirmation and several automations may all want to send one.
     */
    public static function claimConfirmation(Order $order): bool
    {
        return Cache::add("whatsapp-confirmation:{$order->id}", true, now()->addMinutes(5));
    }

    public function sendTemplate(WhatsAppAccount $account, WhatsAppTemplate $template, Order $order, ?int $automationId = null): WhatsAppMessage
    {
        $values = $this->templates->valuesFor($order);
        $phone = (string) $order->customer_phone;

        $message = $this->log($account, $order, $phone, [
            'template_id' => $template->id,
            'automation_id' => $automationId,
            'type' => 'template',
            'body' => $this->templates->render($template->body, $values),
        ]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendTemplate(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            WhatsAppTemplateService::metaName($template->name),
            $template->language,
            $this->templates->sendComponents($template, $values),
        ));
    }

    /**
     * A campaign's template (PRD 13.7): no order behind it, so its buttons
     * carry the campaign and never confirm or cancel anything.
     *
     * @param  array<string, string>  $values
     */
    public function sendCampaign(WhatsAppAccount $account, WhatsAppTemplate $template, WhatsAppCampaign $campaign, string $phone, array $values): WhatsAppMessage
    {
        $message = $this->log($account, null, $phone, [
            'template_id' => $template->id,
            'campaign_id' => $campaign->id,
            'type' => 'template',
            'body' => $this->templates->render($template->body, $values),
        ]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendTemplate(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            WhatsAppTemplateService::metaName($template->name),
            $template->language,
            $this->templates->sendComponents($template, $values, "campaign:{$campaign->id}:"),
        ));
    }

    /**
     * An approved template with sample values, to a phone the team picked.
     * Its buttons carry nothing the bot acts on, so tapping one never
     * touches an order that phone may have.
     */
    public function sendTest(WhatsAppAccount $account, WhatsAppTemplate $template, string $phone): WhatsAppMessage
    {
        $message = $this->log($account, null, $phone, [
            'template_id' => $template->id,
            'type' => 'template',
            'body' => $this->templates->render($template->body, WhatsAppTemplateService::SAMPLE),
        ]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendTemplate(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            WhatsAppTemplateService::metaName($template->name),
            $template->language,
            $this->templates->sendComponents($template, WhatsAppTemplateService::SAMPLE, 'test:'),
        ));
    }

    /**
     * A template a person picked in the inbox, for the customer's order
     * when there is one. Without it the buttons carry nothing to act on.
     */
    public function sendChatTemplate(WhatsAppChat $chat, WhatsAppAccount $account, WhatsAppTemplate $template, ?Order $order, int $sentBy): WhatsAppMessage
    {
        $values = $order !== null ? $this->templates->valuesFor($order) : [];

        $message = $this->log($account, $order, $chat->customer_phone, [
            'template_id' => $template->id,
            'sent_by' => $sentBy,
            'type' => 'template',
            'body' => $this->templates->render($template->body, $values),
        ]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendTemplate(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($chat->customer_phone),
            WhatsAppTemplateService::metaName($template->name),
            $template->language,
            $this->templates->sendComponents($template, $values, $order === null ? 'chat:' : null),
        ));
    }

    /**
     * A photo a person sends from the inbox, already on the private disk.
     *
     * @param  array{path: string, mime: string, size: int}  $photo
     */
    public function sendPhoto(WhatsAppChat $chat, WhatsAppAccount $account, array $photo, ?string $caption, int $sentBy): WhatsAppMessage
    {
        $message = $this->log($account, null, $chat->customer_phone, [
            'sent_by' => $sentBy,
            'type' => 'image',
            'body' => $caption,
            'media_state' => WhatsAppMessage::MEDIA_READY,
            'media_path' => $photo['path'],
            'media_mime' => $photo['mime'],
            'media_size' => $photo['size'],
        ]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendImage(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($chat->customer_phone),
            $client->uploadMedia($account->phone_number_id, (string) Storage::disk(WhatsAppMediaStore::DISK)->get($photo['path']), $photo['mime']),
            $caption,
        ));
    }

    public function sendText(WhatsAppAccount $account, ?Order $order, string $phone, string $body, ?int $automationId = null, ?int $sentBy = null): WhatsAppMessage
    {
        $message = $this->log($account, $order, $phone, ['type' => 'text', 'body' => $body, 'automation_id' => $automationId, 'sent_by' => $sentBy]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendText(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            $body,
        ));
    }

    /**
     * @param  array<int, array{id: string, title: string, description?: string}>  $rows
     */
    public function sendList(WhatsAppAccount $account, ?Order $order, string $phone, string $body, string $buttonLabel, array $rows, ?int $automationId = null): WhatsAppMessage
    {
        $message = $this->log($account, $order, $phone, ['type' => 'interactive', 'body' => $body, 'automation_id' => $automationId]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendList(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            $body,
            $buttonLabel,
            $rows,
        ));
    }

    /**
     * @param  array<int, array{payload: string, text: string}>  $buttons
     */
    public function sendButtons(WhatsAppAccount $account, ?Order $order, string $phone, string $body, array $buttons, ?int $automationId = null): WhatsAppMessage
    {
        $message = $this->log($account, $order, $phone, ['type' => 'interactive', 'body' => $body, 'automation_id' => $automationId]);

        return $this->deliver($message, fn (WhatsAppCloudClient $client): string => $client->sendButtons(
            $account->phone_number_id,
            WhatsAppCloudClient::recipient($phone),
            $body,
            $buttons,
        ));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function log(WhatsAppAccount $account, ?Order $order, string $phone, array $attributes): WhatsAppMessage
    {
        $chat = $this->chats->for($account, $phone);

        $message = WhatsAppMessage::withoutGlobalScopes()->create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'chat_id' => $chat->id,
            'order_id' => $order?->id,
            'direction' => WhatsAppMessage::OUTBOUND,
            'customer_phone' => $phone,
            'customer_phone_hash' => $order->customer_phone_hash ?? WhatsAppOptoutService::hash($phone),
            'status' => WhatsAppMessageStatus::QUEUED,
            ...$attributes,
        ]);

        $this->chats->sent($chat, $message);

        return $message;
    }

    /** With Meta's error number in front, which says what to do about it. */
    private function reason(Throwable $e): string
    {
        $code = $e instanceof RequestException ? $e->response->json('error.code') : null;
        $line = rtrim(strtok($e->getMessage(), "\n") ?: get_class($e), ': ');

        return is_int($code) ? "(#{$code}) {$line}" : $line;
    }

    /**
     * @param  callable(WhatsAppCloudClient): string  $send
     */
    private function deliver(WhatsAppMessage $message, callable $send): WhatsAppMessage
    {
        $account = $message->account()->withoutGlobalScopes()->firstOrFail();

        try {
            $metaId = $send(WhatsAppCloudClient::forToken($account->access_token));

            $message->forceFill([
                'meta_message_id' => $metaId !== '' ? $metaId : null,
                'status' => WhatsAppMessageStatus::SENT,
                'sent_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            // The token is never in the message; the body may name the
            // customer, so only the first line of the error is kept.
            $message->forceFill([
                'status' => WhatsAppMessageStatus::FAILED,
                'error' => mb_substr($this->reason($e), 0, 500),
            ])->save();

            Log::warning("WhatsApp send failed for message #{$message->id} (order #{$message->order_id}): ".get_class($e));
        }

        return $message;
    }
}
