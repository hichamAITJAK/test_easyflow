<?php

namespace App\Jobs\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the auto-confirmation request to one order's customer, off the
 * request. The send is re-checked here, not only when queued: the order
 * may have been confirmed or cancelled by an agent while the job waited, in which case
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
    ) {}

    public function handle(WhatsAppMessenger $messenger): void
    {
        $order = Order::withoutGlobalScope(BusinessScope::class)->find($this->orderId);
        $account = WhatsAppAccount::withoutGlobalScopes()->find($this->accountId);
        $template = WhatsAppTemplate::withoutGlobalScopes()->find($this->templateId);

        if (! $order || ! $account || ! $template || ! $account->isActive() || ! $template->isApproved()) {
            return;
        }

        if (! in_array($order->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true)) {
            return;
        }

        if (trim((string) $order->customer_phone) === '') {
            return;
        }

        if ($order->whatsapp_call_required === 'first' || ! WhatsAppMessenger::claimConfirmation($order)) {
            return;
        }

        $messenger->sendTemplate($account, $template, $order);
    }
}
