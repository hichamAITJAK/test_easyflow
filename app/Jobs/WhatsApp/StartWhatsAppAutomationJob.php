<?php

namespace App\Jobs\WhatsApp;

use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\WhatsAppAutomation;
use App\Services\Operations\WhatsApp\WhatsAppFlowWalker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts one automation for one order, off the request. Not retried: a
 * second walk would message the customer twice.
 */
class StartWhatsAppAutomationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $automationId, public readonly int $orderId) {}

    public function handle(WhatsAppFlowWalker $walker): void
    {
        $automation = WhatsAppAutomation::withoutGlobalScopes()->find($this->automationId);
        $order = Order::withoutGlobalScope(BusinessScope::class)->find($this->orderId);

        if ($automation?->is_active && $order !== null) {
            $walker->start($automation, $order);
        }
    }
}
