<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderCancelReason;
use App\Enums\OrderConfirmationStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppScheduledStep;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\Orders\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Walks one automation's graph for one order (PRD 13.6): takes the yes or
 * no edge out of each condition, runs actions, and turns a wait into a
 * scheduled row the run resumes from. Every step is written to the run.
 */
class WhatsAppFlowWalker
{
    public const NOTE = 'WhatsApp automation';

    /** Statuses an automation may give an order still awaiting an outcome. */
    public const SETTABLE_STATUSES = ['confirmed', 'cancelled', 'fake'];

    public function __construct(
        private readonly WhatsAppConditionEvaluator $conditions,
        private readonly WhatsAppClock $clock,
        private readonly WhatsAppMessenger $messenger,
        private readonly OrderService $orders,
    ) {}

    public function start(WhatsAppAutomation $automation, Order $order): void
    {
        $trigger = $automation->triggerNodeId();

        if ($trigger === null) {
            return;
        }

        $run = WhatsAppAutomationRun::create([
            'business_id' => $automation->business_id,
            'automation_id' => $automation->id,
            'order_id' => $order->id,
            'status' => WhatsAppAutomationRun::RUNNING,
            'steps' => [],
        ]);

        $run->record($trigger, 'trigger', $automation->trigger->value);
        $this->walk($run, $automation, $order, $automation->nextNodeId($trigger));
    }

    public function resume(WhatsAppScheduledStep $step): void
    {
        $step->update(['status' => WhatsAppScheduledStep::DONE]);

        $run = WhatsAppAutomationRun::withoutGlobalScopes()->find($step->run_id);
        $automation = WhatsAppAutomation::withoutGlobalScopes()->find($step->automation_id);

        if ($run === null || $automation === null) {
            return;
        }

        $order = Order::withoutGlobalScope(BusinessScope::class)->find($step->order_id);

        $reason = match (true) {
            $order === null => 'order_deleted',
            ! $automation->is_active => 'automation_off',
            $automation->node($step->node_id) === null => 'step_removed',
            ! $automation->trigger->stillHolds($order) => 'order_moved_on',
            default => null,
        };

        if ($order === null || $reason !== null) {
            $run->record($step->node_id, 'wait', 'dropped', $reason);
            $run->finish(WhatsAppAutomationRun::DROPPED);

            return;
        }

        $run->update(['status' => WhatsAppAutomationRun::RUNNING]);
        $this->walk($run, $automation, $order, $step->node_id);
    }

    private function walk(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, Order $order, ?string $nodeId): void
    {
        try {
            // A saved flow is a tree, so this ends; the cap covers a row
            // edited by hand into a loop.
            for ($i = 0; $nodeId !== null && $i < 100; $i++) {
                $node = $automation->node($nodeId);

                if ($node === null) {
                    break;
                }

                if ($node['type'] === 'condition') {
                    $yes = $this->conditions->passes($node['data']['groups'] ?? [], $order);
                    $run->record($nodeId, 'condition', $yes ? 'yes' : 'no');
                    $nodeId = $automation->nextNodeId($nodeId, $yes ? 'true' : 'false');

                    continue;
                }

                if ($node['type'] === 'delay') {
                    $next = $automation->nextNodeId($nodeId);

                    if ($next !== null) {
                        $this->wait($run, $nodeId, $next, $this->clock->after($node['data']), 'waiting');

                        return;
                    }

                    break;
                }

                if ($node['type'] === 'action' && $this->act($run, $automation, $order, $node) === false) {
                    return;
                }

                $nodeId = $automation->nextNodeId($nodeId);
            }

            $run->finish(WhatsAppAutomationRun::DONE);
        } catch (Throwable $e) {
            // On a sync queue this runs inside the request that created
            // the order: an automation must never take that down with it.
            Log::error("WhatsApp automation run #{$run->id} failed: ".get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
            $run->record((string) $nodeId, 'error', 'failed');
            $run->finish(WhatsAppAutomationRun::FAILED);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @return bool false when the run now waits for quiet hours to end
     */
    private function act(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, Order $order, array $node): bool
    {
        $id = (string) $node['id'];
        $data = $node['data'];

        switch ($data['action'] ?? null) {
            case 'send_template':
                return $this->send($run, $automation, $order, $id, (int) ($data['template_id'] ?? 0));

            case 'set_status':
                $this->setStatus($run, $order, $id, (string) ($data['status'] ?? ''));
                break;

            case 'flag_agent':
                if ($this->awaiting($order)) {
                    $order->forceFill(['whatsapp_agent_requested' => true])->save();
                    $run->record($id, 'flag_agent', 'done');
                } else {
                    $run->record($id, 'flag_agent', 'skipped', 'already_handled');
                }
                break;

            case 'assign_agent':
                $agent = User::where('business_id', $order->business_id)
                    ->where('role', UserRole::CONFIRMATION_AGENT)
                    ->whereKey((int) ($data['agent_id'] ?? 0))
                    ->first();

                if ($agent === null) {
                    $run->record($id, 'assign_agent', 'skipped', 'agent_missing');
                    break;
                }

                $this->orders->assign($order, $agent->id);
                $run->record($id, 'assign_agent', 'done', $agent->name);
                break;
        }

        return true;
    }

    private function send(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, Order $order, string $nodeId, int $templateId): bool
    {
        $account = WhatsAppAccount::withoutGlobalScopes()->find($automation->whatsapp_account_id);
        $template = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_account_id', $automation->whatsapp_account_id)
            ->find($templateId);

        $problem = match (true) {
            ! $account?->isActive() => 'number_inactive',
            ! $template?->isApproved() => 'template_not_approved',
            trim((string) $order->customer_phone) === '' => 'no_phone',
            default => null,
        };

        if ($account === null || $template === null || $problem !== null) {
            $run->record($nodeId, 'send_template', 'skipped', $problem);

            return true;
        }

        $until = $this->clock->quietUntil($account);

        if ($until !== null) {
            $this->wait($run, $nodeId, $nodeId, $until, 'quiet_hours');

            return false;
        }

        $message = $this->messenger->sendTemplate($account, $template, $order, $automation->id);
        $failed = $message->status->value === 'failed';

        if (! $failed) {
            $automation->increment('sent_count');
        }

        $run->record($nodeId, 'send_template', $failed ? 'failed' : 'sent', $template->name);

        return true;
    }

    private function setStatus(WhatsAppAutomationRun $run, Order $order, string $nodeId, string $value): void
    {
        $status = in_array($value, self::SETTABLE_STATUSES, true) ? OrderConfirmationStatus::from($value) : null;

        // Only an open order may be closed by a flow. An agent's decision
        // stands, and two flows can never flip an order back and forth.
        if ($status === null || ! $this->awaiting($order)) {
            $run->record($nodeId, 'set_status', 'skipped', 'already_handled');

            return;
        }

        $cancelling = $status === OrderConfirmationStatus::CANCELLED;
        $this->orders->updateStatus(
            $order,
            null,
            $status,
            $cancelling ? OrderCancelReason::CLIENT_UNREACHABLE : null,
            $cancelling ? self::NOTE : null,
        );

        $order->statusEvents()->withoutGlobalScopes()
            ->whereNull('changed_by_user_id')
            ->where('to_status', $status->value)
            ->latest('id')
            ->limit(1)
            ->update(['note' => self::NOTE]);

        $run->record($nodeId, 'set_status', 'done', $status->value);
    }

    private function awaiting(Order $order): bool
    {
        return in_array($order->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true);
    }

    private function wait(WhatsAppAutomationRun $run, string $nodeId, string $resumeAt, CarbonImmutable $until, string $why): void
    {
        WhatsAppScheduledStep::create([
            'business_id' => $run->business_id,
            'automation_id' => $run->automation_id,
            'order_id' => $run->order_id,
            'run_id' => $run->id,
            'node_id' => $resumeAt,
            'run_at' => $until,
        ]);

        $run->record($nodeId, 'wait', $why, $until->toISOString());
        $run->update(['status' => WhatsAppAutomationRun::WAITING]);
    }
}
