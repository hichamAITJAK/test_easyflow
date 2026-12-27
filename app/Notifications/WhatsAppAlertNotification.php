<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\WhatsAppAlert;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Notifications\Notification;

/**
 * A WhatsApp customer waits for a person. The push names the order only:
 * the phone and the message never leave the app.
 */
class WhatsAppAlertNotification extends Notification
{
    public function __construct(private readonly WhatsAppAlert $alert, private readonly ?string $reference) {}

    /**
     * @return array<int, class-string>
     */
    public function via(User $notifiable): array
    {
        return [ExpoPushChannel::class];
    }

    /**
     * @return array{title: string, body: string, data: array<string, mixed>}
     */
    public function toExpoPush(User $notifiable): array
    {
        $locale = $notifiable->locale ?? null;

        return [
            'title' => __('A WhatsApp customer needs you', [], $locale),
            'body' => $this->reference
                ? __('Order :reference is waiting for an answer.', ['reference' => $this->reference], $locale)
                : __('A new contact is waiting for an answer.', [], $locale),
            'data' => ['type' => 'whatsapp_alert', 'order_id' => $this->alert->order_id],
        ];
    }
}
