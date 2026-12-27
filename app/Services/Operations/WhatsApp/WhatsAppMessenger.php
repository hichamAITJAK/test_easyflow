<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends on behalf of a linked number and logs every message. A failed
 * send is kept with its error and status FAILED so the order's timeline
 * shows it, and the order simply stays on the agent path (PRD 13.5).
 */
class WhatsAppMessenger
{
    public function __construct(private readonly WhatsAppTemplateService $templates) {}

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

    public function sendText(WhatsAppAccount $account, ?Order $order, string $phone, string $body, ?int $automationId = null): WhatsAppMessage
    {
        $message = $this->log($account, $order, $phone, ['type' => 'text', 'body' => $body, 'automation_id' => $automationId]);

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
        return WhatsAppMessage::withoutGlobalScopes()->create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'order_id' => $order?->id,
            'direction' => WhatsAppMessage::OUTBOUND,
            'customer_phone' => $phone,
            'customer_phone_hash' => $order->customer_phone_hash ?? WhatsAppOptoutService::hash($phone),
            'status' => WhatsAppMessageStatus::QUEUED,
            ...$attributes,
        ]);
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
                'error' => mb_substr(strtok($e->getMessage(), "\n") ?: get_class($e), 0, 500),
            ])->save();

            Log::warning("WhatsApp send failed for message #{$message->id} (order #{$message->order_id}): ".get_class($e));
        }

        return $message;
    }
}
