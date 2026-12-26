<?php

use App\Enums\OrderDeliveryStatus;
use App\Enums\WhatsAppAutomationTrigger;
use App\Enums\WhatsAppTemplateStatus;
use App\Events\Order\OrderCreated;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppMessage;
use App\Services\Operations\Orders\OrderService;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function fakeMetaOk(): void
{
    // A closure: every send gets its own Meta id, like the real API.
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);
}

test('a new order gets the confirmation template when auto-confirmation is on', function () {
    fakeMetaOk();
    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['auto_confirmation_enabled' => true]);
    $template = waTemplate($account);
    $account->update(['confirmation_template_id' => $template->id]);

    $order = makeOrder($user->business_id, ['reference' => 'EF-1']);
    OrderCreated::dispatch($order);

    $message = WhatsAppMessage::withoutGlobalScopes()->where('order_id', $order->id)->first();
    expect($message)->not->toBeNull()
        ->and($message->template_id)->toBe($template->id)
        ->and($message->status->value)->toBe('sent')
        ->and($message->body)->toContain('EF-1');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/222/messages')
        && $request['to'] === '212600000000'
        && $request['template']['name'] === 'order_confirmation'
        && $request['template']['components'][0]['parameters'][0]['text'] === 'Jane'
        && $request['template']['components'][1]['parameters'][0]['payload'] === 'confirm');
});

test('nothing is sent without an approved template, for a test order, or when disabled', function () {
    fakeMetaOk();
    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['auto_confirmation_enabled' => true]);
    $template = waTemplate($account, ['status' => WhatsAppTemplateStatus::PENDING]);
    $account->update(['confirmation_template_id' => $template->id]);

    OrderCreated::dispatch(makeOrder($user->business_id));
    expect(WhatsAppMessage::withoutGlobalScopes()->count())->toBe(0);

    $template->update(['status' => WhatsAppTemplateStatus::APPROVED]);
    OrderCreated::dispatch(makeOrder($user->business_id, ['is_test' => true]));
    expect(WhatsAppMessage::withoutGlobalScopes()->count())->toBe(0);

    $account->update(['auto_confirmation_enabled' => false]);
    OrderCreated::dispatch(makeOrder($user->business_id));
    expect(WhatsAppMessage::withoutGlobalScopes()->count())->toBe(0);
});

test('a failed send is kept with its error and the order stays with agents', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Recipient not on WhatsApp']], 400)]);

    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['auto_confirmation_enabled' => true]);
    $template = waTemplate($account);
    $account->update(['confirmation_template_id' => $template->id]);

    $order = makeOrder($user->business_id);
    OrderCreated::dispatch($order);

    $message = WhatsAppMessage::withoutGlobalScopes()->where('order_id', $order->id)->first();
    expect($message->status->value)->toBe('failed')
        ->and($message->error)->not->toBeEmpty()
        ->and($order->fresh()->confirmation_status->value)->toBe('new');
});

test('a delivery automation fires on out-for-delivery for its stores only', function () {
    fakeMetaOk();
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account, ['name' => 'out_for_delivery', 'buttons' => []]);
    $storeA = makeStore($user->business_id);
    $storeB = makeStore($user->business_id);

    $automation = WhatsAppAutomation::withoutGlobalScopes()->create([
        'business_id' => $user->business_id,
        'whatsapp_account_id' => $account->id,
        'name' => 'OFD',
        'trigger' => WhatsAppAutomationTrigger::OUT_FOR_DELIVERY,
        'flow' => WhatsAppAutomation::linearFlow(WhatsAppAutomationTrigger::OUT_FOR_DELIVERY, $template->id, [$storeA->id]),
        'is_active' => true,
    ]);

    $service = app(OrderService::class);

    $inScope = makeOrder($user->business_id, ['store_id' => $storeA->id, 'confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'in_transit']);
    $outOfScope = makeOrder($user->business_id, ['store_id' => $storeB->id, 'confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'in_transit']);

    $service->updateDeliveryStatus($inScope, OrderDeliveryStatus::OUT_FOR_DELIVERY);
    $service->updateDeliveryStatus($outOfScope, OrderDeliveryStatus::OUT_FOR_DELIVERY);

    expect(WhatsAppMessage::withoutGlobalScopes()->where('order_id', $inScope->id)->count())->toBe(1)
        ->and(WhatsAppMessage::withoutGlobalScopes()->where('order_id', $outOfScope->id)->count())->toBe(0)
        ->and($automation->fresh()->sent_count)->toBe(1);

    $automation->update(['is_active' => false]);
    $third = makeOrder($user->business_id, ['store_id' => $storeA->id, 'confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'in_transit']);
    $service->updateDeliveryStatus($third, OrderDeliveryStatus::OUT_FOR_DELIVERY);
    expect(WhatsAppMessage::withoutGlobalScopes()->where('order_id', $third->id)->count())->toBe(0);
});

test('an order sends from the number assigned to its store, else the default', function () {
    fakeMetaOk();

    $user = makeBusinessUser();
    $default = waAccount($user->business_id, ['is_default' => true, 'auto_confirmation_enabled' => true]);
    $second = waAccount($user->business_id, ['phone_number_id' => '333', 'is_default' => false, 'auto_confirmation_enabled' => true]);
    $default->update(['confirmation_template_id' => waTemplate($default)->id]);
    $second->update(['confirmation_template_id' => waTemplate($second)->id]);

    $storeA = makeStore($user->business_id);
    $storeB = makeStore($user->business_id);
    app(WhatsAppAccountService::class)->assignStores($second, [$storeA->id]);

    $fromA = makeOrder($user->business_id, ['store_id' => $storeA->id]);
    $fromB = makeOrder($user->business_id, ['store_id' => $storeB->id]);
    OrderCreated::dispatch($fromA);
    OrderCreated::dispatch($fromB);

    expect(WhatsAppMessage::withoutGlobalScopes()->where('order_id', $fromA->id)->value('whatsapp_account_id'))->toBe($second->id)
        ->and(WhatsAppMessage::withoutGlobalScopes()->where('order_id', $fromB->id)->value('whatsapp_account_id'))->toBe($default->id);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/333/messages'));
});
