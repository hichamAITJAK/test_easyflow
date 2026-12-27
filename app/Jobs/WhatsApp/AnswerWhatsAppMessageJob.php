<?php

namespace App\Jobs\WhatsApp;

use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppMessage;
use App\Services\Operations\WhatsApp\WhatsAppFlowWalker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Walks the keyword automation a customer's message started. Sent after
 * the webhook's response, not to the queue: someone is waiting for the
 * answer. Not retried, a second walk would answer twice.
 */
class AnswerWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $automationId,
        public readonly int $messageId,
        public readonly string $keyword,
    ) {}

    public function handle(WhatsAppFlowWalker $walker): void
    {
        $automation = WhatsAppAutomation::withoutGlobalScopes()->find($this->automationId);
        $message = WhatsAppMessage::withoutGlobalScopes()->find($this->messageId);

        if ($automation?->is_active && $message !== null) {
            $walker->answer($automation, $message, $this->keyword);
        }
    }
}
