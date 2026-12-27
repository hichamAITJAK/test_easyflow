<?php

use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Enums\UserRole;
use App\Enums\WhatsAppTemplateStatus;
use App\Events\Order\OrderCreated;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppScheduledStep;
use App\Services\Operations\Orders\OrderService;
use App\Services\Operations\WhatsApp\WhatsAppConditionEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo(now('Africa/Casablanca')->setTime(14, 0)));

/**
 * A straight flow: trigger, then each step in turn. A condition continues
 * on its "yes" branch.
 *
 * @param  array<int, array{0: string, 1: array<string, mixed>}>  $steps
 */
function waFlow(string $trigger, array $steps): array
{
    $nodes = [['id' => 't', 'type' => 'trigger', 'data' => ['trigger' => $trigger]]];
    $edges = [];

    foreach ($steps as $i => [$type, $data]) {
        $previous = end($nodes);
        $nodes[] = ['id' => "s{$i}", 'type' => $type, 'data' => $data];
        $edges[] = [
            'id' => "e{$i}",
            'source' => $previous['id'],
            'target' => "s{$i}",
            'sourceHandle' => $previous['type'] === 'condition' ? 'true' : null,
        ];
    }

    return ['nodes' => $nodes, 'edges' => $edges];
}

function waAutomation(WhatsAppAccount $account, array $flow): WhatsAppAutomation
{
    return WhatsAppAutomation::withoutGlobalScopes()->create([
        'business_id' => $account->business_id,
        'whatsapp_account_id' => $account->id,
        'name' => 'Flow',
        'trigger' => $flow['nodes'][0]['data']['trigger'],
        'flow' => $flow,
        'is_active' => true,
    ]);
}

function waSentCount(Order $order): int
{
    return WhatsAppMessage::withoutGlobalScopes()->where('order_id', $order->id)->where('direction', 'out')->count();
}

function waSend(int $templateId): array
{
    return ['action', ['action' => 'send_template', 'template_id' => $templateId]];
}

const WA_WAIT_3H = ['delay', ['mode' => 'delay', 'amount' => 3, 'unit' => 'hours']];

test('a wait holds the message until it is due, then sends it once', function () {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    $automation = waAutomation($account, waFlow('order_created', [WA_WAIT_3H, waSend(waTemplate($account)->id)]));
    $order = makeOrder($account->business_id);
    OrderCreated::dispatch($order);

    $this->travel(179)->minutes();
    $this->artisan('whatsapp:run-due-steps')->assertSuccessful();
    expect(waSentCount($order))->toBe(0);

    $this->travel(2)->minutes();
    $this->artisan('whatsapp:run-due-steps');
    $this->artisan('whatsapp:run-due-steps');

    $run = WhatsAppAutomationRun::withoutGlobalScopes()->sole();
    expect(waSentCount($order))->toBe(1)
        ->and($automation->fresh()->sent_count)->toBe(1)
        ->and($run->status)->toBe('done')
        ->and(array_column($run->steps, 'result'))->toBe(['order_created', 'waiting', 'sent']);
});

test('a waiting message is dropped when it no longer applies', function (Closure $change, string $reason) {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    $automation = waAutomation($account, waFlow('order_created', [WA_WAIT_3H, waSend(waTemplate($account)->id)]));
    $order = makeOrder($account->business_id);
    OrderCreated::dispatch($order);

    $change($order, $automation);
    $this->travel(4)->hours();
    $this->artisan('whatsapp:run-due-steps');

    $run = WhatsAppAutomationRun::withoutGlobalScopes()->sole();
    expect(waSentCount($order))->toBe(0)
        ->and($run->status)->toBe('dropped')
        ->and(last($run->steps)['detail'])->toBe($reason);
})->with([
    'order confirmed' => [fn ($order) => app(OrderService::class)->updateStatus($order, null, OrderConfirmationStatus::CONFIRMED), 'order_moved_on'],
    'order deleted' => [fn ($order) => $order->delete(), 'order_deleted'],
    'switched off' => [fn ($order, $automation) => $automation->update(['is_active' => false]), 'automation_off'],
    'step removed' => [fn ($order, $automation) => $automation->update(['flow' => waFlow('order_created', [])]), 'step_removed'],
]);

test('a condition takes the no branch', function () {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    $yes = waTemplate($account);
    $no = waTemplate($account, ['name' => 'other', 'meta_template_id' => 'tpl-2']);
    $flow = waFlow('order_created', [
        ['condition', ['groups' => [[['field' => 'total_amount', 'op' => 'gte', 'value' => 500]]]]],
        waSend($yes->id),
    ]);
    $flow['nodes'][] = ['id' => 'n', 'type' => 'action', 'data' => ['action' => 'send_template', 'template_id' => $no->id]];
    $flow['edges'][] = ['id' => 'en', 'source' => 's0', 'target' => 'n', 'sourceHandle' => 'false'];
    waAutomation($account, $flow);

    OrderCreated::dispatch($small = makeOrder($account->business_id, ['total_amount' => 100]));
    OrderCreated::dispatch($big = makeOrder($account->business_id, ['total_amount' => 500]));

    $sent = fn (Order $o) => WhatsAppMessage::withoutGlobalScopes()->where('order_id', $o->id)->pluck('template_id')->all();
    expect($sent($small))->toBe([$no->id])->and($sent($big))->toBe([$yes->id]);
});

test('rules combine with and inside a group and or between groups', function () {
    $businessId = makeBusinessUser()->business_id;
    makeOrder($businessId);
    $order = makeOrder($businessId, ['customer_city' => ' FES ', 'total_amount' => 300, 'source_platform' => 'shopify']);
    $rule = fn (string $field, string $op, mixed $value) => compact('field', 'op', 'value');
    $passes = fn (array ...$groups) => app(WhatsAppConditionEvaluator::class)->passes($groups, $order);

    $city = $rule('customer_city', 'in', ['Rabat', 'Fès']);
    $expensive = $rule('total_amount', 'gte', 301);

    expect($passes([$city]))->toBeTrue()
        ->and($passes([$city, $expensive]))->toBeFalse()
        ->and($passes([$city, $expensive], [$rule('total_amount', 'lte', 300)]))->toBeTrue()
        ->and($passes([$rule('customer_city', 'not_in', ['Fès'])]))->toBeFalse()
        ->and($passes([$rule('source_platform', 'in', ['shopify'])]))->toBeTrue()
        ->and($passes([$rule('customer_type', 'is', 'returning')]))->toBeTrue()
        ->and($passes([$rule('customer_type', 'is', 'first_time')]))->toBeFalse()
        ->and($passes([$rule('is_blacklisted', 'is', 'no')]))->toBeTrue()
        ->and($passes([$rule('customer_replied', 'is', 'no')]))->toBeTrue()
        ->and($passes([$rule('call_attempts', 'gte', 1)]))->toBeFalse()
        ->and($passes([]))->toBeFalse();

    app(OrderService::class)->updateStatus($order, null, OrderConfirmationStatus::NO_ANSWER);
    expect($passes([$rule('call_attempts', 'gte', 1)]))->toBeTrue()
        ->and($passes([$rule('confirmation_status', 'in', ['no_answer'])]))->toBeTrue();
});

test('at a time waits for its next occurrence on the local clock', function () {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    waAutomation($account, waFlow('order_created', [['delay', ['mode' => 'at_time', 'time' => '10:00']], waSend(waTemplate($account)->id)]));
    OrderCreated::dispatch(makeOrder($account->business_id));

    $runAt = WhatsAppScheduledStep::withoutGlobalScopes()->sole()->run_at->setTimezone('Africa/Casablanca');
    expect($runAt->format('Y-m-d H:i'))->toBe(now('Africa/Casablanca')->addDay()->format('Y-m-d').' 10:00');
});

test('quiet hours hold a message until they end, across midnight', function () {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id, ['quiet_start' => '22:00', 'quiet_end' => '08:00']);
    waAutomation($account, waFlow('order_created', [waSend(waTemplate($account)->id)]));

    OrderCreated::dispatch($day = makeOrder($account->business_id));
    expect(waSentCount($day))->toBe(1);

    $this->travelTo(now('Africa/Casablanca')->setTime(23, 30));
    OrderCreated::dispatch($night = makeOrder($account->business_id));
    expect(waSentCount($night))->toBe(0);

    $this->travelTo(now('Africa/Casablanca')->addDay()->setTime(7, 59));
    $this->artisan('whatsapp:run-due-steps');
    expect(waSentCount($night))->toBe(0);

    $this->travelTo(now('Africa/Casablanca')->setTime(8, 1));
    $this->artisan('whatsapp:run-due-steps');
    expect(waSentCount($night))->toBe(1);
});

test('actions flag, assign and close an open order, and never overrule an agent', function () {
    $user = makeBusinessUser();
    $agent = User::factory()->create(['business_id' => $user->business_id, 'role' => UserRole::CONFIRMATION_AGENT]);
    $account = waAccount($user->business_id);
    waAutomation($account, waFlow('order_created', [
        ['action', ['action' => 'flag_agent']],
        ['action', ['action' => 'assign_agent', 'agent_id' => $agent->id]],
    ]));
    waAutomation($account, waFlow('no_answer', [['action', ['action' => 'set_status', 'status' => 'cancelled']]]));
    // Would flip the order back if a closed order could be reopened.
    waAutomation($account, waFlow('order_cancelled', [['action', ['action' => 'set_status', 'status' => 'confirmed']]]));

    $order = makeOrder($user->business_id);
    OrderCreated::dispatch($order);

    expect($order->fresh()->whatsapp_agent_requested)->toBeTrue()
        ->and($order->fresh()->assigned_agent_id)->toBe($agent->id);

    app(OrderService::class)->updateStatus($order->fresh(), null, OrderConfirmationStatus::NO_ANSWER);

    $order = $order->fresh();
    expect($order->confirmation_status)->toBe(OrderConfirmationStatus::CANCELLED)
        ->and($order->whatsapp_agent_requested)->toBeFalse()
        ->and($order->statusEvents()->where('to_status', 'cancelled')->value('note'))->toBe('WhatsApp automation');
});

test('an unapproved template is skipped, logged, and the flow goes on', function () {
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    $pending = waTemplate($account, ['status' => WhatsAppTemplateStatus::PENDING]);
    waAutomation($account, waFlow('delivered', [waSend($pending->id), ['action', ['action' => 'flag_agent']]]));

    $order = makeOrder($account->business_id, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'out_for_delivery']);
    app(OrderService::class)->updateDeliveryStatus($order, OrderDeliveryStatus::DELIVERED);

    $steps = WhatsAppAutomationRun::withoutGlobalScopes()->sole()->steps;
    expect(waSentCount($order))->toBe(0)
        ->and($steps[1]['detail'])->toBe('template_not_approved')
        ->and($steps[2]['result'])->toBe('skipped');
});

test('the canvas saves, reopens and updates a flow', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $flow = waFlow('no_answer', [
        ['condition', ['groups' => [[['field' => 'call_attempts', 'op' => 'gte', 'value' => 3]]]]],
        WA_WAIT_3H,
        waSend(waTemplate($account)->id),
    ]);
    $flow['nodes'][0]['data']['junk'] = 'x';

    $this->actingAs($user)->get(route('whatsapp.automations.create'))
        ->assertInertia(fn ($page) => $page->component('whatsapp/automation-builder')->where('automation', null)->has('triggers', 11));

    $this->post(route('whatsapp.automations.flow.store'), ['name' => 'Rappel', 'is_active' => true, 'whatsapp_account_id' => $account->id, 'flow' => $flow])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('whatsapp.automations.edit', $automation = WhatsAppAutomation::withoutGlobalScopes()->sole()));

    expect($automation->trigger->value)->toBe('no_answer')
        ->and($automation->flow['nodes'][0]['data'])->toBe(['trigger' => 'no_answer'])
        ->and($automation->flow['nodes'])->toHaveCount(4);

    $this->get(route('whatsapp.automations.edit', $automation))
        ->assertInertia(fn ($page) => $page->where('automation.name', 'Rappel')->has('automation.flow.nodes', 4)->has('runs', 0));

    $this->put(route('whatsapp.automations.flow.update', $automation), ['name' => 'Autre', 'is_active' => false, 'flow' => $flow])->assertSessionHasNoErrors();
    expect($automation->fresh()->name)->toBe('Autre')->and($automation->fresh()->is_active)->toBeFalse();

    $other = makeBusinessUser();
    $this->actingAs($other)->get(route('whatsapp.automations.edit', $automation))->assertNotFound();
    $this->put(route('whatsapp.automations.flow.update', $automation), ['name' => 'x', 'is_active' => true, 'flow' => $flow])->assertNotFound();
    $this->post(route('whatsapp.automations.flow.store'), ['name' => 'x', 'is_active' => true, 'whatsapp_account_id' => $account->id, 'flow' => $flow])->assertNotFound();
});

test('a broken flow is refused with the step at fault', function (Closure $break, string $key) {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $foreign = waTemplate(waAccount(makeBusinessUser()->business_id, ['phone_number_id' => '999']));
    $flow = $break(waFlow('order_created', [WA_WAIT_3H, waSend(waTemplate($account)->id)]), $foreign->id);

    $this->actingAs($user)
        ->post(route('whatsapp.automations.flow.store'), ['name' => 'x', 'is_active' => true, 'whatsapp_account_id' => $account->id, 'flow' => $flow])
        ->assertSessionHasErrors([$key]);

    expect(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'another business template' => [fn ($f, $id) => array_replace_recursive($f, ['nodes' => [2 => ['data' => ['template_id' => $id]]]]), 'nodes.s1'],
    'wait too long' => [fn ($f) => array_replace_recursive($f, ['nodes' => [1 => ['data' => ['amount' => 9999]]]]), 'nodes.s0'],
    'empty condition' => [fn () => waFlow('order_created', [['condition', ['groups' => [[]]]], ['action', ['action' => 'flag_agent']]]), 'nodes.s0'],
    'no action' => [fn () => waFlow('order_created', [WA_WAIT_3H]), 'flow'],
    'unreached step' => [fn ($f) => ['nodes' => $f['nodes'], 'edges' => [$f['edges'][0]]], 'flow'],
    'a loop' => [fn ($f) => ['nodes' => $f['nodes'], 'edges' => [
        ['source' => 's0', 'target' => 's1', 'sourceHandle' => null],
        ['source' => 's1', 'target' => 's0', 'sourceHandle' => null],
    ]], 'flow'],
    'two triggers' => [fn ($f) => ['nodes' => [...$f['nodes'], ['id' => 't2', 'type' => 'trigger', 'data' => ['trigger' => 'delivered']]], 'edges' => $f['edges']], 'flow'],
]);

test('quiet hours are saved, cleared and checked', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $route = route('whatsapp.accounts.quiet-hours', $account);

    $this->actingAs($user)->put($route, ['quiet_start' => '22:00', 'quiet_end' => '08:00'])->assertSessionHasNoErrors();
    expect($account->fresh()->quiet_start)->toBe('22:00');

    $this->put($route, ['quiet_start' => '22:00', 'quiet_end' => null])->assertSessionHasErrors('quiet_end');
    $this->put($route, ['quiet_start' => null, 'quiet_end' => null])->assertSessionHasNoErrors();
    expect($account->fresh()->quiet_start)->toBeNull();

    $this->actingAs(makeBusinessUser())->put($route, ['quiet_start' => null, 'quiet_end' => null])->assertNotFound();
});
