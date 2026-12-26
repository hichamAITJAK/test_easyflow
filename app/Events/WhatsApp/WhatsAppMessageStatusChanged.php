<?php

namespace App\Events\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Meta reported an outbound message as sent, delivered, read or failed. */
class WhatsAppMessageStatusChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly WhatsAppMessage $message,
        public readonly WhatsAppMessageStatus $fromStatus,
        public readonly WhatsAppMessageStatus $toStatus,
    ) {}
}
