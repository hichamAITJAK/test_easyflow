<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderCancelReason;
use App\Enums\OrderConfirmationStatus;
use App\Enums\UserRole;
use App\Enums\WhatsAppAutomationTrigger;
use App\Enums\WhatsAppTemplateCategory;
use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppScheduledStep;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\Orders\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Walks one automation's graph for one order, or for one message a
 * customer wrote (PRD 13.6): takes the yes or
 * no edge out of each condition, runs actions, and turns a wait into a
 * scheduled row the run resumes from. Every step is written to the run.
 */
class WhatsAppFlowWalker
{
    public const NOTE = 'WhatsApp automation';

    /** Statuses an automation may give an order still awaiting an outcome. */
    public const SETTABLE_STATUSES = ['confirmed', 'cancelled', 'fake'];

    /** A keyword automation answers the same customer once in this long. */
    public const ANSWER_EVERY_MINUTES = 60;

    public function __construct(
        private readonly WhatsAppConditionEvaluator $conditions,
        private readonly WhatsAppClock $clock,
        private readonly WhatsAppMessenger $messenger,
        private readonly OrderService $orders,
        private readonly WhatsAppReplyText $replies,
        private readonly WhatsAppOptoutService $optouts,
        private readonly WhatsAppAlertService $alerts,
        private readonly WhatsAppCancelReasons $cancelReasons,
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

    /**
     * Answer a customer's message. Counting and claiming happen under a
     * lock on the automation: two messages in the same second still get
     * one answer.
     */
    public function answer(WhatsAppAutomation $automation, WhatsAppMessage $message, string $keyword): void
    {
        $trigger = $automation->triggerNodeId();

        if ($trigger === null || $automation->trigger !== WhatsAppAutomationTrigger::MESSAGE_RECEIVED) {
            return;
        }

        $hash = WhatsAppOptoutService::hash($message->customer_phone);
        $order = $this->orderBehind($message, $hash);

        $run = DB::transaction(function () use ($automation, $order, $hash): ?WhatsAppAutomationRun {
            WhatsAppAutomation::withoutGlobalScopes()->whereKey($automation->id)->lockForUpdate()->first();

            $answered = WhatsAppAutomationRun::withoutGlobalScopes()
                ->where('automation_id', $automation->id)
                ->where('customer_phone_hash', $hash)
                ->where('created_at', '>', now()->subMinutes(self::ANSWER_EVERY_MINUTES))
                ->exists();

            return $answered ? null : WhatsAppAutomationRun::create([
                'business_id' => $automation->business_id,
                'automation_id' => $automation->id,
                'order_id' => $order?->id,
                'customer_phone_hash' => $hash,
                'status' => WhatsAppAutomationRun::RUNNING,
                'steps' => [],
            ]);
        });

        if ($run === null) {
            return;
        }

        $run->record($trigger, 'trigger', $automation->trigger->value, $keyword);
        $this->walk($run, $automation, $order, $automation->nextNodeId($trigger), $message);
    }

    /** The order the customer quoted, else their latest one. */
    private function orderBehind(WhatsAppMessage $message, string $hash): ?Order
    {
        $quoted = $message->reply_to_meta_message_id
            ? WhatsAppMessage::withoutGlobalScopes()
                ->where('whatsapp_account_id', $message->whatsapp_account_id)
                ->where('meta_message_id', $message->reply_to_meta_message_id)
                ->value('order_id')
            : null;

        $orders = fn () => Order::withoutGlobalScope(BusinessScope::class)->where('business_id', $message->business_id);

        return ($quoted ? $orders()->whereKey($quoted)->first() : null) ?? $orders()
            ->where('customer_phone_hash', $hash)
            ->where('is_test', false)
            ->latest('ordered_at')
            ->latest('id')
            ->first();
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

    private function walk(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, ?Order $order, ?string $nodeId, ?WhatsAppMessage $message = null): void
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
                    // Conditions are about an order: without one, none holds.
                    $yes = $order !== null && $this->conditions->passes($node['data']['groups'] ?? [], $order);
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

                if ($node['type'] === 'action' && $this->act($run, $automation, $order, $node, $message) === false) {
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
    private function act(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, ?Order $order, array $node, ?WhatsAppMessage $message): bool
    {
        $id = (string) $node['id'];
        $data = $node['data'];

        if (in_array($data['action'] ?? null, ['send_text', 'send_buttons'], true)) {
            $this->reply($run, $automation, $order, $id, $data, $message);

            return true;
        }

        if (in_array($data['action'] ?? null, ['alert_team', 'stop_bot'], true)) {
            $this->alert($run, $automation, $order, $id, $data['action'], $message);

            return true;
        }

        if ($order === null) {
            $run->record($id, (string) ($data['action'] ?? 'action'), 'skipped', 'no_order');

            return true;
        }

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

            case 'flag_edit':
                if ($this->awaiting($order)) {
                    $order->forceFill(['whatsapp_edit_requested' => true])->save();
                    $run->record($id, 'flag_edit', 'done');
                } else {
                    $run->record($id, 'flag_edit', 'skipped', 'already_handled');
                }
                break;

            case 'require_call':
                if ($this->awaiting($order)) {
                    $order->forceFill(['whatsapp_agent_requested' => true, 'whatsapp_call_required' => $data['mode'] ?? 'confirm'])->save();
                    $run->record($id, 'require_call', 'done');
                } else {
                    $run->record($id, 'require_call', 'skipped', 'already_handled');
                }
                break;

            case 'tag_order':
                $order->addWhatsAppTag((string) ($data['tag'] ?? ''));
                $run->record($id, 'tag_order', 'done', (string) ($data['tag'] ?? ''));
                break;

            case 'cancel_reasons':
                $this->askWhy($run, $automation, $order, $id, $message);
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

    /**
     * A free text back to the customer who wrote. Quiet hours do not hold
     * it: the customer is there, waiting.
     *
     * @param  array<string, mixed>  $data
     */
    private function reply(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, ?Order $order, string $nodeId, array $data, ?WhatsAppMessage $message): void
    {
        $account = WhatsAppAccount::withoutGlobalScopes()->find($automation->whatsapp_account_id);

        $problem = match (true) {
            $message === null => 'no_message',
            ! $account?->isActive() => 'number_inactive',
            $this->optouts->has($automation->business_id, (string) $run->customer_phone_hash) => 'opted_out',
            default => null,
        };

        if ($account === null || $message === null || $problem !== null) {
            $run->record($nodeId, (string) $data['action'], 'skipped', $problem ?? 'number_inactive');

            return;
        }

        $text = $this->replies->for((string) ($data['text'] ?? ''), $data['text_without_order'] ?? null, $order, $account);

        if ($text === null) {
            $run->record($nodeId, (string) $data['action'], 'skipped', 'no_order');

            return;
        }

        $buttons = $data['buttons'] ?? [];
        $sent = $buttons === []
            ? $this->messenger->sendText($account, $order, $message->customer_phone, $text, $automation->id)
            : $this->messenger->sendButtons($account, $order, $message->customer_phone, $text, $buttons, $automation->id);
        $failed = $sent->status->value === 'failed';

        if (! $failed) {
            $automation->increment('sent_count');
        }

        $run->record($nodeId, (string) $data['action'], $failed ? 'failed' : 'sent');
    }

    /** Bring a person in; `stop_bot` also keeps the bot quiet meanwhile. */
    private function alert(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, ?Order $order, string $nodeId, string $action, ?WhatsAppMessage $message): void
    {
        $account = WhatsAppAccount::withoutGlobalScopes()->find($automation->whatsapp_account_id);
        $phone = $message->customer_phone ?? trim((string) $order?->customer_phone);

        if ($account === null || $phone === '') {
            $run->record($nodeId, $action, 'skipped', $account === null ? 'number_inactive' : 'no_phone');

            return;
        }

        $this->alerts->raise(
            $account,
            $order,
            $phone,
            $action === 'stop_bot' ? 'agent' : ($automation->recipe === 'delivery_delayed' ? 'delivery_delayed' : 'automation'),
            $message?->body,
            $action === 'stop_bot' ? null : $automation->name,
            $action === 'stop_bot',
        );
        $run->record($nodeId, $action, 'done');
    }

    private function askWhy(WhatsAppAutomationRun $run, WhatsAppAutomation $automation, Order $order, string $nodeId, ?WhatsAppMessage $message): void
    {
        $account = WhatsAppAccount::withoutGlobalScopes()->find($automation->whatsapp_account_id);

        $problem = match (true) {
            $message === null => 'no_message',
            ! $account?->isActive() => 'number_inactive',
            ! $this->awaiting($order) => 'already_handled',
            default => null,
        };

        if ($message === null || $account === null || $problem !== null) {
            $run->record($nodeId, 'cancel_reasons', 'skipped', $problem ?? 'number_inactive');

            return;
        }

        $language = preg_match('/\p{Arabic}/u', (string) $message->body) === 1 ? 'ar' : 'fr';
        $failed = $this->cancelReasons->ask($account, $order, $message->customer_phone, $language, $automation->id)->status->value === 'failed';

        if (! $failed) {
            $automation->increment('sent_count');
        }

        $run->record($nodeId, 'cancel_reasons', $failed ? 'failed' : 'sent');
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
            $template->category === WhatsAppTemplateCategory::MARKETING
                && $this->optouts->has($automation->business_id, WhatsAppOptoutService::hash((string) $order->customer_phone)) => 'opted_out',
            $template->hasConfirmationButtons() && $order->whatsapp_call_required === 'first' => 'call_first',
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

        // Right after the order is created, only one request to confirm goes out.
        if ($automation->trigger === WhatsAppAutomationTrigger::ORDER_CREATED
            && $template->hasConfirmationButtons()
            && ! WhatsAppMessenger::claimConfirmation($order)) {
            $run->record($nodeId, 'send_template', 'skipped', 'already_asked');

            return true;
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
