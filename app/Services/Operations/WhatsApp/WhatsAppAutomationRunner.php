<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Jobs\WhatsApp\SendWhatsAppTemplateJob;
use App\Jobs\WhatsApp\StartWhatsAppAutomationJob;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppTemplate;

/**
 * What an order event sets off (PRD 13.5, 13.6): the auto-confirmation
 * request, and every active automation on the order's number whose
 * trigger matches. Only queues; WhatsAppFlowWalker does the walking.
 */
class WhatsAppAutomationRunner
{
    public function run(Order $order, WhatsAppAutomationTrigger $trigger): void
    {
        if (! config('services.whatsapp.enabled', true) || $order->is_test) {
            return;
        }

        $account = $this->accountFor($order);

        if ($account === null) {
            return;
        }

        $automations = WhatsAppAutomation::withoutGlobalScopes()
            ->where('business_id', $order->business_id)
            ->where('whatsapp_account_id', $account->id)
            ->where('trigger', $trigger->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            // "Refused", then "returned" as the parcel travels back, is one event.
            ->reject(fn (WhatsAppAutomation $a): bool => $trigger === WhatsAppAutomationTrigger::RETURNED && $this->alreadyRan($a, $order))
            // Only one confirmation request goes out per order: the one
            // written for returning customers comes before the general one.
            ->sortByDesc(fn (WhatsAppAutomation $a): bool => $a->isForReturningCustomers());

        foreach ($automations as $automation) {
            StartWhatsAppAutomationJob::dispatch($automation->id, $order->id);
        }

        if ($trigger === WhatsAppAutomationTrigger::ORDER_CREATED) {
            // Leaves the automations the time to ask for a call first.
            $this->queueAutoConfirmation($order, $account, $automations->isEmpty() ? 0 : 10);
        }
    }

    private function queueAutoConfirmation(Order $order, WhatsAppAccount $account, int $delay): void
    {
        if (! $account->auto_confirmation_enabled || ! $account->confirmation_template_id) {
            return;
        }

        if (! $this->approved($account->confirmation_template_id, $account)) {
            return;
        }

        SendWhatsAppTemplateJob::dispatch($order->id, $account->id, $account->confirmation_template_id)->delay($delay);
    }

    private function alreadyRan(WhatsAppAutomation $automation, Order $order): bool
    {
        return WhatsAppAutomationRun::withoutGlobalScopes()
            ->where('automation_id', $automation->id)
            ->where('order_id', $order->id)
            ->exists();
    }

    /**
     * The active number this order sends from: the one assigned to its
     * store, else the business's default (PRD 13.3).
     */
    public function accountFor(Order $order): ?WhatsAppAccount
    {
        $base = fn () => WhatsAppAccount::withoutGlobalScopes()
            ->where('business_id', $order->business_id)
            ->where('status', 'active');

        if ($order->store_id !== null) {
            $assigned = $base()
                ->whereHas('stores', fn ($q) => $q->where('stores.id', $order->store_id))
                ->first();

            if ($assigned !== null) {
                return $assigned;
            }
        }

        return $base()->orderByDesc('is_default')->orderBy('id')->first();
    }

    private function approved(int $templateId, WhatsAppAccount $account): bool
    {
        return WhatsAppTemplate::withoutGlobalScopes()
            ->whereKey($templateId)
            ->where('whatsapp_account_id', $account->id)
            ->where('status', 'approved')
            ->exists();
    }
}
