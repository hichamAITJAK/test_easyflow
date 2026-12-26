<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Jobs\WhatsApp\SendWhatsAppTemplateJob;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppTemplate;

/**
 * Phase 1 of the automation engine (PRD 13.5, 13.6): on an order event,
 * queue the auto-confirmation request and every active automation whose
 * trigger matches and whose store condition the order passes. Delay and
 * at-time nodes arrive with Phase 2; today every action runs now.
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

        if ($trigger === WhatsAppAutomationTrigger::ORDER_CREATED) {
            $this->queueAutoConfirmation($order, $account);
        }

        $automations = WhatsAppAutomation::withoutGlobalScopes()
            ->where('business_id', $order->business_id)
            ->where('whatsapp_account_id', $account->id)
            ->where('trigger', $trigger->value)
            ->where('is_active', true)
            ->get();

        foreach ($automations as $automation) {
            $templateId = $automation->templateId();
            $storeIds = $automation->storeIds();

            if ($templateId === null || ($storeIds !== null && ! in_array((int) $order->store_id, $storeIds, true))) {
                continue;
            }

            if (! $this->approved($templateId, $account)) {
                continue;
            }

            SendWhatsAppTemplateJob::dispatch($order->id, $account->id, $templateId, $automation->id);
        }
    }

    private function queueAutoConfirmation(Order $order, WhatsAppAccount $account): void
    {
        if (! $account->auto_confirmation_enabled || ! $account->confirmation_template_id) {
            return;
        }

        if (! $this->approved($account->confirmation_template_id, $account)) {
            return;
        }

        SendWhatsAppTemplateJob::dispatch($order->id, $account->id, $account->confirmation_template_id, null, requiresAwaitingOutcome: true);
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
