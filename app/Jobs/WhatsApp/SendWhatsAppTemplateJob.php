<?php

namespace App\Jobs\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one template to one order's customer, off the request. The send
 * is re-checked here, not only when queued: the order may have been
 * confirmed or cancelled by an agent while the job waited, in which case
 * a confirmation request would only confuse the customer.
 *
 * Not retried: WhatsAppMessenger records a failure on the message row,
 * and the order is already on the agent path (PRD 13.5 guards).
 */
class SendWhatsAppTemplateJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $orderId,
        public readonly int $accountId,
        public readonly int $templateId,
        public readonly ?int $automationId = null,
        /** True for the auto-confirmation request, which only makes sense while the order awaits an outcome. */
        public readonly bool $requiresAwaitingOutcome = false,
    ) {}

    public function handle(WhatsAppMessenger $messenger): void
    {
        $order = Order::withoutGlobalScopes()->find($this->orderId);
        $account = WhatsAppAccount::withoutGlobalScopes()->find($this->accountId);
        $template = WhatsAppTemplate::withoutGlobalScopes()->find($this->templateId);

        if (! $order || ! $account || ! $template || ! $account->isActive() || ! $template->isApproved()) {
            return;
        }

        if ($this->requiresAwaitingOutcome && ! in_array($order->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true)) {
            return;
        }

        if (trim((string) $order->customer_phone) === '') {
            return;
        }

        $message = $messenger->sendTemplate($account, $template, $order, $this->automationId);

        if ($this->automationId && $message->status->value !== 'failed') {
            WhatsAppAutomation::withoutGlobalScopes()->whereKey($this->automationId)->increment('sent_count');
        }
    }
}
