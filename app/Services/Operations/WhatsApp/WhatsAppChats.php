<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAlert;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use Carbon\CarbonInterface;

/**
 * Keeps the inbox's chats up to date as messages come and go (PRD 13.12).
 */
class WhatsAppChats
{
    /** How long the bot stays out once a person answered. */
    public const PAUSE_HOURS = 24;

    /** The customer's chat with this number, made on the first message. */
    public function for(WhatsAppAccount $account, string $phone): WhatsAppChat
    {
        $hash = WhatsAppOptoutService::hash($phone);
        $key = ['whatsapp_account_id' => $account->id, 'customer_phone_hash' => $hash];

        return WhatsAppChat::withoutGlobalScopes()->where($key)->first()
            // Two messages in the same second: the unique key decides.
            ?? WhatsAppChat::withoutGlobalScopes()->createOrFirst($key, [
                'business_id' => $account->business_id,
                'customer_phone' => $phone,
                'order_id' => $this->latestOrderId($account->business_id, $hash),
            ]);
    }

    public function received(WhatsAppChat $chat, WhatsAppMessage $message, ?CarbonInterface $writtenAt, ?string $name): void
    {
        // Meta may deliver late: its own clock decides the 24 hours.
        $writtenAt ??= now();
        $writtenAt = $writtenAt->isFuture() ? now() : $writtenAt;
        $last = $chat->last_inbound_at;

        $chat->forceFill([
            'customer_name' => filled($name) ? mb_substr((string) $name, 0, 120) : $chat->customer_name,
            'order_id' => $message->order_id ?? $chat->order_id ?? $this->latestOrderId($chat->business_id, $chat->customer_phone_hash),
            'last_message_id' => $message->id,
            'last_message_at' => $message->created_at,
            'last_inbound_at' => $last !== null && $last->gt($writtenAt) ? $last : $writtenAt,
        ])->save();

        WhatsAppChat::withoutGlobalScopes()->whereKey($chat->id)->increment('unread_count');
    }

    public function sent(WhatsAppChat $chat, WhatsAppMessage $message): void
    {
        // A campaign to thousands must not push the chats people are
        // working on down the list.
        if ($message->campaign_id !== null) {
            return;
        }

        $chat->forceFill([
            'order_id' => $message->order_id ?? $chat->order_id,
            'last_message_id' => $message->id,
            'last_message_at' => $message->created_at,
        ])->save();
    }

    /** A person wrote: the chat is read, and the bot leaves it to them. */
    public function answered(WhatsAppChat $chat): void
    {
        $chat->forceFill(['unread_count' => 0, 'bot_paused_until' => now()->addHours(self::PAUSE_HOURS)])->save();
    }

    public function pauseBot(WhatsAppChat $chat, bool $paused): void
    {
        $chat->forceFill(['bot_paused_until' => $paused ? now()->addHours(self::PAUSE_HOURS) : null])->save();

        // A customer who asked for a person pauses the bot too.
        if (! $paused) {
            WhatsAppAlert::withoutGlobalScopes()
                ->where('business_id', $chat->business_id)
                ->where('customer_phone_hash', $chat->customer_phone_hash)
                ->whereNull('resolved_at')
                ->update(['pauses_until' => null]);
        }
    }

    /**
     * Forget a customer: the chats, the words and the files go. The rows
     * stay without them, so counts and costs still add up.
     *
     * @return list<string> the files to delete once the database agreed
     */
    public function erase(int $businessId, string $phone): array
    {
        $hash = WhatsAppOptoutService::hash($phone);
        $chats = WhatsAppChat::withoutGlobalScopes()->where('business_id', $businessId)->where('customer_phone_hash', $hash)->pluck('id');
        $messages = WhatsAppMessage::withoutGlobalScopes()->whereIn('chat_id', $chats);
        $files = (clone $messages)->whereNotNull('media_path')->pluck('media_path')->all();

        $messages->update([
            'body' => null,
            'customer_phone' => encrypt('', false),
            'media_id' => null,
            'media_state' => null,
            'media_path' => null,
            'media_name' => null,
        ]);

        WhatsAppChat::withoutGlobalScopes()->whereIn('id', $chats)->delete();

        return array_values($files);
    }

    private function latestOrderId(int $businessId, string $hash): ?int
    {
        return Order::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('customer_phone_hash', $hash)
            ->where('is_test', false)
            ->whereNull('deleted_at')
            ->latest('ordered_at')
            ->latest('id')
            ->value('id');
    }
}
