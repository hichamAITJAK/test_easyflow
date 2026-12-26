<?php

namespace App\Events\WhatsApp;

use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A customer wrote back (text, button tap or list choice), already stored
 * as an inbound whatsapp_messages row and linked to an order when one
 * matched (PRD 13.9). The confirmation flow has already acted on it; this
 * is for anything else that wants to know (Phase 3 keyword automations).
 */
class WhatsAppInboundReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly WhatsAppMessage $message) {}
}
