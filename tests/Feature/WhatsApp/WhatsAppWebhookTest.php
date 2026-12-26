<?php

use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\OrderStatusEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\Orders\OrderService;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('services.whatsapp.app_secret', 'app-secret');
    config()->set('services.whatsapp.verify_token', 'verify-me');
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out.'.uniqid()]]])]);
});

function waAccount(int $businessId, array $overrides = []): WhatsAppAccount
{
    return WhatsAppAccount::withoutGlobalScopes()->create([
        'business_id' => $businessId,
        'waba_id' => '111',
        'phone_number_id' => '222',
        'display_phone_number' => '+212 600-000000',
        'access_token' => 'token',
        'status' => 'active',
        ...$overrides,
    ]);
}

function waTemplate(WhatsAppAccount $account, array $overrides = []): WhatsAppTemplate
{
    return WhatsAppTemplate::withoutGlobalScopes()->create([
        'business_id' => $account->business_id,
        'whatsapp_account_id' => $account->id,
        'name' => 'order_confirmation',
        'language' => 'fr',
        'category' => 'utility',
        'body' => 'Bonjour {{customer_name}}, confirmez {{order_reference}} ?',
        'buttons' => [
            ['type' => 'quick_reply', 'text' => 'Confirmer', 'payload' => 'confirm'],
            ['type' => 'quick_reply', 'text' => 'Modifier', 'payload' => 'edit'],
            ['type' => 'quick_reply', 'text' => 'Annuler', 'payload' => 'cancel'],
        ],
        'status' => WhatsAppTemplateStatus::APPROVED,
        'meta_template_id' => 'tpl-1',
        ...$overrides,
    ]);
}

function signedWebhook(array $payload): TestResponse
{
    $body = json_encode($payload);

    return test()->call('POST', '/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
    ], $body);
}

function inboundPayload(string $phoneNumberId, array $message): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => '111',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['display_phone_number' => '212600000000', 'phone_number_id' => $phoneNumberId],
                    'messages' => [$message],
                ],
            ]],
        ]],
    ];
}

test('meta verifies the webhook with the configured token', function () {
    $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')
        ->assertOk()
        ->assertSee('12345');

    $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=12345')
        ->assertForbidden();
});

test('an unsigned webhook is refused', function () {
    $this->postJson('/webhooks/whatsapp', ['object' => 'whatsapp_business_account'])->assertStatus(401);
});

test('a confirm button tap confirms the order and credits the customer', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account);
    $order = makeOrder($user->business_id, ['confirmation_status' => 'assigned', 'assigned_agent_id' => $user->id]);

    WhatsAppMessage::withoutGlobalScopes()->create([
        'business_id' => $user->business_id,
        'whatsapp_account_id' => $account->id,
        'order_id' => $order->id,
        'template_id' => $template->id,
        'direction' => 'out',
        'customer_phone' => '+212600000000',
        'customer_phone_hash' => $order->customer_phone_hash,
        'type' => 'template',
        'meta_message_id' => 'wamid.sent1',
        'status' => 'sent',
    ]);

    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.in1',
        'timestamp' => (string) time(),
        'type' => 'button',
        'context' => ['from' => '212600000000', 'id' => 'wamid.sent1'],
        'button' => ['payload' => 'confirm', 'text' => 'Confirmer'],
    ]))->assertOk();

    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::CONFIRMED);

    $event = OrderStatusEvent::withoutGlobalScopes()->where('order_id', $order->id)->latest('id')->first();
    expect($event->to_status)->toBe('confirmed')
        ->and($event->changed_by_user_id)->toBeNull()
        ->and($event->note)->toBe(WhatsAppInboundHandler::NOTE_CUSTOMER);

    $inbound = WhatsAppMessage::withoutGlobalScopes()->where('meta_message_id', 'wamid.in1')->first();
    expect($inbound)->not->toBeNull()
        ->and($inbound->order_id)->toBe($order->id)
        ->and($inbound->button_payload)->toBe('confirm');

    // A replayed delivery does nothing twice.
    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.in1',
        'type' => 'button',
        'context' => ['id' => 'wamid.sent1'],
        'button' => ['payload' => 'confirm', 'text' => 'Confirmer'],
    ]))->assertOk();

    expect(WhatsAppMessage::withoutGlobalScopes()->where('meta_message_id', 'wamid.in1')->count())->toBe(1);
});

test('a cancel tap asks for a reason and the list choice cancels the order', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $order = makeOrder($user->business_id, ['confirmation_status' => 'new']);

    // No context id: the order is found from the customer's phone.
    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.cancel',
        'type' => 'button',
        'button' => ['payload' => 'cancel', 'text' => 'Annuler'],
    ]))->assertOk();

    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::NEW);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/222/messages')
        && ($request['type'] ?? null) === 'interactive'
        && ($request['interactive']['type'] ?? null) === 'list');

    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.reason',
        'type' => 'interactive',
        'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'cancel_reason:price_too_high', 'title' => 'Prix trop élevé']],
    ]))->assertOk();

    $order->refresh();
    expect($order->confirmation_status)->toBe(OrderConfirmationStatus::CANCELLED)
        ->and($order->cancellation_reason_code->value)->toBe('price_too_high');
});

test('an edit tap flags the order for a human and never edits it', function () {
    $user = makeBusinessUser();
    waAccount($user->business_id);
    $order = makeOrder($user->business_id, ['confirmation_status' => 'assigned', 'total_amount' => 150]);

    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.edit',
        'type' => 'button',
        'button' => ['payload' => 'edit', 'text' => 'Modifier'],
    ]))->assertOk();

    $order->refresh();
    expect($order->whatsapp_edit_requested)->toBeTrue()
        ->and($order->confirmation_status)->toBe(OrderConfirmationStatus::ASSIGNED)
        ->and((float) $order->total_amount)->toBe(150.0);

    // The agent's outcome clears the flag.
    app(OrderService::class)->updateStatus($order, $user, OrderConfirmationStatus::CONFIRMED);
    expect($order->fresh()->whatsapp_edit_requested)->toBeFalse();
});

test('a confirmed order ignores a late confirm tap', function () {
    $user = makeBusinessUser();
    waAccount($user->business_id);
    $order = makeOrder($user->business_id, ['confirmation_status' => 'submitted_to_courier']);

    signedWebhook(inboundPayload('222', [
        'from' => '212600000000',
        'id' => 'wamid.late',
        'type' => 'button',
        'button' => ['payload' => 'confirm', 'text' => 'Confirmer'],
    ]))->assertOk();

    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::SUBMITTED_TO_COURIER);
    expect(OrderStatusEvent::withoutGlobalScopes()->where('order_id', $order->id)->count())->toBe(0);
});

test('status updates move a message forward only', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);

    $message = WhatsAppMessage::withoutGlobalScopes()->create([
        'business_id' => $user->business_id,
        'whatsapp_account_id' => $account->id,
        'direction' => 'out',
        'customer_phone' => '0600000000',
        'customer_phone_hash' => hash('sha256', '0600000000'),
        'type' => 'template',
        'meta_message_id' => 'wamid.s',
        'status' => 'sent',
    ]);

    $status = fn (string $s) => signedWebhook([
        'object' => 'whatsapp_business_account',
        'entry' => [['id' => '111', 'changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '222'],
            'statuses' => [['id' => 'wamid.s', 'status' => $s, 'timestamp' => (string) time(), 'conversation' => ['id' => 'conv1']]],
        ]]]]],
    ])->assertOk();

    $status('read');
    expect($message->fresh()->status)->toBe(WhatsAppMessageStatus::READ);

    $status('delivered');
    expect($message->fresh()->status)->toBe(WhatsAppMessageStatus::READ)
        ->and($message->fresh()->conversation_id)->toBe('conv1');
});

test('a template review updates its status and rejection reason', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account, ['status' => WhatsAppTemplateStatus::PENDING]);

    signedWebhook([
        'object' => 'whatsapp_business_account',
        'entry' => [['id' => '111', 'changes' => [['field' => 'message_template_status_update', 'value' => [
            'event' => 'REJECTED',
            'message_template_id' => 'tpl-1',
            'message_template_name' => 'order_confirmation',
            'message_template_language' => 'fr',
            'reason' => 'INVALID_FORMAT',
        ]]]]],
    ])->assertOk();

    $template->refresh();
    expect($template->status)->toBe(WhatsAppTemplateStatus::REJECTED)
        ->and($template->rejection_reason)->toBe('INVALID_FORMAT');
});
