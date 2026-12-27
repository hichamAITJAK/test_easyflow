<?php

use App\Enums\OrderConfirmationStatus;
use App\Models\Business;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use App\Services\Operations\WhatsApp\WhatsAppUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Morocco is on UTC+1: 23:30 UTC is already the next day there.
    $this->travelTo('2026-12-27 12:00:00');
    config(['services.whatsapp.cost_usd' => ['utility' => 0.02, 'marketing' => 0.04, 'service' => 0.02]]);
});

function waSent(WhatsAppAccount $account, array $overrides = [], ?string $at = null): WhatsAppMessage
{
    $message = WhatsAppMessage::withoutGlobalScopes()->create([
        'business_id' => $account->business_id,
        'whatsapp_account_id' => $account->id,
        'direction' => 'out',
        'customer_phone' => '212600000000',
        'customer_phone_hash' => 'hash',
        'type' => 'template',
        'status' => 'delivered',
        'meta_message_id' => 'wamid.'.uniqid('', true),
        ...$overrides,
    ]);

    if ($at !== null) {
        $message->forceFill(['created_at' => $at])->saveQuietly();
    }

    return $message;
}

test('usage counts messages, prices what meta bills and compares with the period before', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $utility = waTemplate($account);
    $marketing = waTemplate($account, ['name' => 'cross_sell', 'category' => 'marketing']);

    waSent($account, ['template_id' => $utility->id, 'status' => 'read']);
    waSent($account, ['template_id' => $utility->id, 'billing_category' => 'utility', 'billed' => false]);
    waSent($account, ['template_id' => $marketing->id]);
    waSent($account, ['template_id' => $marketing->id, 'status' => 'failed']);
    waSent($account, ['template_id' => $marketing->id, 'status' => 'sent']);
    waSent($account, ['template_id' => $marketing->id, 'status' => 'queued']);
    waSent($account, ['type' => 'text']);
    waSent($account, ['type' => 'text', 'billing_category' => 'service', 'billed' => true]);
    waSent($account, ['template_id' => $utility->id], '2026-12-15 10:00:00');
    waSent(waAccount(makeBusinessUser()->business_id), []);

    $this->actingAs($user)->get(route('whatsapp.usage.index', ['period' => '7d']))->assertOk()->assertInertia(fn ($page) => $page
        ->component('whatsapp/usage')
        ->where('usage.range', ['from' => '2026-12-21', 'to' => '2026-12-27'])
        ->has('usage.days', 7)
        ->where('usage.totals.sent', 7)
        ->where('usage.totals.delivered', 5)
        ->where('usage.totals.read', 1)
        ->where('usage.totals.failed', 1)
        ->where('usage.totals.free', 2)
        ->where('usage.totals.paid', 3)
        ->where('usage.totals.cost', 0.08)
        ->where('usage.previous.sent', 1)
        ->where('usage.categories', fn ($rows) => collect($rows)->pluck('sent', 'category')->all() === ['utility' => 2, 'marketing' => 3, 'service' => 2])
        ->has('usage.templates', 2)
        ->has('usage.numbers', 1));
});

test('days follow the clock in Morocco', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    waSent($account, [], '2026-12-25 23:30:00');

    $usage = app(WhatsAppUsage::class)->overview($user->business_id, '7d');

    expect(collect($usage['days'])->firstWhere('date', '2026-12-26')['sent']['utility'])->toBe(1)
        ->and(collect($usage['days'])->firstWhere('date', '2026-12-25')['sent']['utility'])->toBe(0);
});

test('a tap counts once and an order only when the bot confirmed it', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account);

    foreach ([[true, false], [false, false], [true, true]] as [$byBot, $isTest]) {
        $order = makeOrder($user->business_id, ['is_test' => $isTest]);
        $sent = waSent($account, ['template_id' => $template->id, 'order_id' => $order->id]);

        foreach ([1, 2] as $ignored) {
            waSent($account, [
                'direction' => 'in', 'type' => 'button', 'status' => 'received', 'button_payload' => 'confirm',
                'template_id' => $template->id, 'order_id' => $order->id, 'reply_to_meta_message_id' => $sent->meta_message_id,
            ]);
        }

        DB::table('order_status_events')->insert([
            'business_id' => $user->business_id, 'order_id' => $order->id, 'from_status' => 'new',
            'to_status' => OrderConfirmationStatus::CONFIRMED->value,
            'note' => $byBot ? WhatsAppInboundHandler::NOTE_CUSTOMER : null, 'created_at' => now(),
        ]);
    }

    $usage = app(WhatsAppUsage::class)->overview($user->business_id, '7d');

    expect($usage['totals']['replied'])->toBe(3)
        ->and($usage['totals']['confirmed'])->toBe(1)
        ->and($usage['templates'][0]['confirmed'])->toBe(1);
});

test('usage is filtered by number and store, of the own business only', function () {
    $user = makeBusinessUser();
    $first = waAccount($user->business_id);
    $second = waAccount($user->business_id, ['phone_number_id' => '333']);
    $store = Store::factory()->create(['business_id' => $user->business_id]);
    waSent($first);
    waSent($second, ['order_id' => makeOrder($user->business_id, ['store_id' => $store->id])->id]);
    waSent($second);

    $total = fn (array $query): int => app(WhatsAppUsage::class)->overview($user->business_id, '7d', ...$query)['totals']['sent'];

    expect($total([]))->toBe(3)->and($total([$second->id]))->toBe(2)->and($total([null, $store->id]))->toBe(1);

    $other = waAccount(makeBusinessUser()->business_id);
    $this->actingAs($user)->get(route('whatsapp.usage.index', ['number' => $other->id]))->assertSessionHasErrors('number');
});

test('the budget says when the month will go over it', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);

    foreach (range(1, 27) as $ignored) {
        waSent($account);
    }

    $this->actingAs($user)->put(route('whatsapp.usage.budget'), ['budget' => 0])->assertSessionHasErrors('budget');
    $this->actingAs($user)->put(route('whatsapp.usage.budget'), ['budget' => 100])->assertSessionHasNoErrors();

    $business = Business::find($user->business_id);
    $usage = app(WhatsAppUsage::class);
    expect($usage->budget($business))->toMatchArray(['limit' => 100.0, 'spent' => 0.54, 'projected' => 0.62, 'passes_on' => null]);

    $business->update(['whatsapp_monthly_budget' => 0.57]);
    expect($usage->budget($business)['passes_on'])->toBe('2026-12-29');

    $this->actingAs($user)->put(route('whatsapp.usage.budget'), ['budget' => null])->assertSessionHasNoErrors();
    expect($business->refresh()->whatsapp_monthly_budget)->toBeNull();
});

test('the export has a line per day, store and template, and no formula', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $store = Store::factory()->create(['business_id' => $user->business_id, 'name' => '=HYPERLINK("x")']);
    $order = makeOrder($user->business_id, ['store_id' => $store->id]);
    $template = waTemplate($account);
    waSent($account, ['template_id' => $template->id, 'order_id' => $order->id]);
    waSent($account, ['template_id' => $template->id, 'order_id' => $order->id], '2026-12-27 08:00:00');

    $csv = $this->actingAs($user)->get(route('whatsapp.usage.export', ['period' => '7d']))->assertOk()->streamedContent();

    expect(explode("\n", trim($csv)))->toHaveCount(2)
        ->and($csv)->toContain('2026-12-27,"212 600-000000","\'=HYPERLINK(""x"")",order_confirmation,utility,2,2,0,0,0,2,0.04');
});

test('meta tells with the delivery whether a message is billed', function (array $pricing, string $category, bool $billed) {
    $account = waAccount(makeBusinessUser()->business_id);
    $message = waSent($account, ['status' => 'sent']);

    app(WhatsAppInboundHandler::class)->handleStatus(['id' => $message->meta_message_id, 'status' => 'delivered', 'pricing' => $pricing]);
    // The read status comes without it.
    app(WhatsAppInboundHandler::class)->handleStatus(['id' => $message->meta_message_id, 'status' => 'read']);

    expect($message->refresh()->billing_category)->toBe($category)->and($message->billed)->toBe($billed);
})->with([
    'utility' => [['billable' => true, 'type' => 'regular', 'category' => 'utility'], 'utility', true],
    'marketing lite' => [['type' => 'regular', 'category' => 'marketing_lite'], 'marketing', true],
    'free tier' => [['billable' => false, 'type' => 'free_customer_service', 'category' => 'service', 'subtype' => 'free_tier'], 'service', false],
    'older webhook' => [['billable' => false, 'category' => 'utility'], 'utility', false],
]);

test('the number page has its totals and one bar per slot', function (string $period, int $bars) {
    Http::fake();
    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['last_synced_at' => now()]);
    waSent($account, ['automation_id' => 7]);
    waSent($account, ['status' => 'failed']);
    waSent($account, ['status' => 'sent']);

    $this->actingAs($user)->get(route('whatsapp.numbers.show', [$account, 'period' => $period]))->assertInertia(fn ($page) => $page
        ->has('stats.bars', $bars)
        ->where('stats.totals.sent', 3)
        ->where('stats.bars', fn ($rows) => collect($rows)->firstWhere('sent', 3) == ['delivered' => 1, 'failed' => 1, 'waiting' => 1, 'sent' => 3, 'cost' => 0.02] + collect($rows)->firstWhere('sent', 3)));

    $this->actingAs($user)->get(route('whatsapp.numbers.show', [$account, 'period' => $period, 'automation' => 7]))->assertInertia(fn ($page) => $page
        ->where('stats.totals.sent', 3)
        ->where('stats.bars', fn ($rows) => collect($rows)->sum('sent') === 1));
})->with([['24h', 24], ['7d', 28], ['30d', 30]]);

test('a store is given a number from the numbers page, or left to the default', function () {
    $user = makeBusinessUser();
    waAccount($user->business_id);
    $second = waAccount($user->business_id, ['phone_number_id' => '333', 'is_default' => false]);
    $store = Store::factory()->create(['business_id' => $user->business_id]);
    $url = route('whatsapp.stores.number', $store);

    $this->actingAs($user)->put($url, ['whatsapp_account_id' => $second->id])->assertSessionHasNoErrors();
    expect($second->stores()->pluck('stores.id')->all())->toBe([$store->id]);

    $this->actingAs($user)->put($url, ['whatsapp_account_id' => null])->assertSessionHasNoErrors();
    expect($second->stores()->count())->toBe(0);

    $foreign = waAccount(makeBusinessUser()->business_id);
    $this->actingAs($user)->put($url, ['whatsapp_account_id' => $foreign->id])->assertSessionHasErrors('whatsapp_account_id');
    $this->actingAs(makeBusinessUser())->put($url, ['whatsapp_account_id' => null])->assertNotFound();
});

test('a test message goes out with sample values and buttons that touch no order', function () {
    fakeMetaOk();
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account);
    $url = route('whatsapp.accounts.test', $account);

    $this->actingAs($user)->post($url, ['phone' => '0612345678', 'template_id' => $template->id])->assertSessionHasNoErrors();
    Http::assertSent(fn ($request) => $request['to'] === '212612345678'
        && $request['template']['components'][0]['parameters'][0]['text'] === 'Fatima'
        && $request['template']['components'][1]['parameters'][0]['payload'] === 'test:0');

    $order = makeOrder($user->business_id, ['customer_phone' => '0612345678', 'confirmation_status' => 'new']);
    app(WhatsAppInboundHandler::class)->handleMessage($account, [
        'id' => 'wamid.tap', 'from' => '212612345678', 'type' => 'button', 'button' => ['text' => 'Confirmer', 'payload' => 'test:0'],
        'context' => ['id' => WhatsAppMessage::withoutGlobalScopes()->where('direction', 'out')->value('meta_message_id')],
    ]);
    expect($order->refresh()->confirmation_status)->toBe(OrderConfirmationStatus::NEW);

    $this->actingAs($user)->post($url, ['phone' => 'abc', 'template_id' => $template->id])->assertSessionHasErrors('phone');
    WhatsAppTemplate::withoutGlobalScopes()->whereKey($template->id)->update(['status' => 'draft']);
    $this->actingAs($user)->post($url, ['phone' => '0612345678', 'template_id' => $template->id])->assertSessionHasErrors('template_id');
    $this->actingAs(makeBusinessUser())->post($url, ['phone' => '0612345678', 'template_id' => $template->id])->assertNotFound();
});

test('a test message meta refuses is reported', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'no']], 400)]);
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);

    $this->actingAs($user)
        ->post(route('whatsapp.accounts.test', $account), ['phone' => '0612345678', 'template_id' => waTemplate($account)->id])
        ->assertSessionHasErrors('phone');
});
