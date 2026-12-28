<?php

namespace App\Jobs\WhatsApp;

use App\Models\WhatsAppMessage;
use App\Services\Operations\WhatsApp\WhatsAppMediaStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Copies the photo, voice message or file a customer sent.
 */
class FetchWhatsAppMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(public readonly int $messageId) {}

    public function handle(WhatsAppMediaStore $media): void
    {
        $message = WhatsAppMessage::withoutGlobalScopes()->find($this->messageId);

        if ($message !== null) {
            $media->fetch($message);
        }
    }

    /** The inbox then offers to try again. */
    public function failed(?Throwable $e): void
    {
        WhatsAppMessage::withoutGlobalScopes()
            ->whereKey($this->messageId)
            ->whereNull('media_path')
            ->first()
            ?->forceFill(['media_state' => WhatsAppMessage::MEDIA_FAILED])
            ->save();
    }
}
