<?php

use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppAutomationTrigger;
use App\Events\Order\OrderCreated;
use App\Jobs\WhatsApp\SubmitWhatsAppTemplateJob;
use App\Models\CustomerOptout;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAlert;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppScheduledStep;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppAutomationRunner;
use App\Services\Operations\WhatsApp\WhatsAppButtonActions;
use App\Services\Operations\WhatsApp\WhatsAppFlowValidator;
use App\Services\Operations\WhatsApp\WhatsAppFlowWalker;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use App\Services\Operations\WhatsApp\WhatsAppOptoutService;
use App\Services\Operations\WhatsApp\WhatsAppRecipes;
use App\Services\Operations\WhatsApp\WhatsAppReplyText;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/** A number with every ready-made message approved, and these switched on. */
function rcAccount(string ...$on): WhatsAppAccount
{
    fakeMetaOk();
    $account = waAccount(makeBusinessUser()->business_id);
    app(WhatsAppRecipes::class)->install($account);
    WhatsAppTemplate::withoutGlobalScopes()->update(['status' => 'approved']);
    WhatsAppAutomation::withoutGlobalScopes()->whereIn('recipe', $on)->update(['is_active' => true]);

    return $account;
}

function rcOrder(WhatsAppAccount $account, array $overrides = []): Order
{
    return makeOrder($account->business_id, [
        'customer_name' => 'Fatima Zahra', 'customer_phone' => '0612345678',
        'customer_phone_hash' => WhatsAppOptoutService::hash('0612345678'),
        'confirmation_status' => 'new', ...$overrides,
    ]);
}

function rcWrite(WhatsAppAccount $account, array $payload): void
{
    app(WhatsAppInboundHandler::class)->handleMessage($account, [
        'id' => 'wamid.'.uniqid('', true), 'from' => '212612345678', 'timestamp' => (string) now()->timestamp, ...$payload,
    ]);
    app()->terminate();
    (fn () => $this->terminatingCallbacks = [])->call(app());
}

function rcText(WhatsAppAccount $account, string $text): void
{
    rcWrite($account, ['type' => 'text', 'text' => ['body' => $text]]);
}

function rcTap(WhatsAppAccount $account, string $payload, ?string $context = null): void
{
    rcWrite($account, ['type' => 'button', 'button' => ['payload' => $payload, 'text' => 'x'], ...($context ? ['context' => ['id' => $context]] : [])]);
}

/** @return array<int, string> names of the templates sent */
function rcSent(): array
{
    return WhatsAppMessage::withoutGlobalScopes()->where('type', 'template')->orderBy('id')->get()
        ->map(fn (WhatsAppMessage $m): string => $m->template()->withoutGlobalScopes()->first()->name)->all();
}

test('every ready-made automation can be saved as it is', function () {
    $account = rcAccount();
    $recipes = app(WhatsAppRecipes::class)->for($account);

    foreach ($recipes as $recipe) {
        expect(app(WhatsAppFlowValidator::class)->validate($recipe['flow'], $account))->toBe($recipe['flow'], $recipe['key']);
    }

    expect(array_unique(array_column($recipes, 'key')))->toHaveCount(32);
});

test('every ready-made message respects what Meta accepts', function () {
    foreach (app(WhatsAppTemplateService::class)->defaults() as $template) {
        $name = $template['name'];
        expect(mb_strlen($template['body']))->toBeLessThanOrEqual(1024, $name)
            ->and(mb_strlen((string) $template['footer']))->toBeLessThanOrEqual(60, $name)
            ->and(preg_match('/^\s*\{\{|\}\}\W*$/u', $template['body']))->toBe(0, $name)
            ->and(array_diff(WhatsAppReplyText::variables($template['body']), WhatsAppTemplate::VARIABLES))->toBe([], $name);

        foreach ($template['buttons'] as $button) {
            expect(mb_strlen($button['text']))->toBeLessThanOrEqual(25, $name)
                ->and(WhatsAppButtonActions::PAYLOADS)->toContain($button['payload']);
        }
    }
});

test('installing twice adds nothing and keeps what was changed', function () {
    $account = rcAccount();
    WhatsAppAutomation::withoutGlobalScopes()->where('recipe', 'order_received')->update(['name' => 'Mine', 'is_active' => true]);

    expect(app(WhatsAppRecipes::class)->install($account))->toBe(0)
        ->and(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(32)
        ->and(WhatsAppAutomation::withoutGlobalScopes()->where('recipe', 'order_received')->value('name'))->toBe('Mine')
        ->and(WhatsAppTemplate::withoutGlobalScopes()->count())->toBe(15);

    $this->artisan('whatsapp:install-defaults')->assertSuccessful();
    expect(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(32);
});

test('a new order gets one confirmation request, whoever wants to send it', function () {
    $account = rcAccount('order_received', 'returning_customer');
    $account->update(['auto_confirmation_enabled' => true, 'confirmation_template_id' => WhatsAppTemplate::withoutGlobalScopes()->where('name', 'order_confirmation')->value('id')]);

    OrderCreated::dispatch(rcOrder($account));
    expect(rcSent())->toBe(['order_confirmation']);

    Order::withoutGlobalScopes()->update(['delivery_status' => 'delivered', 'confirmation_status' => 'submitted_to_courier']);
    OrderCreated::dispatch($second = rcOrder($account));
    expect(rcSent())->toBe(['order_confirmation', 'vip_confirmation'])
        ->and($second->fresh()->whatsapp_tags)->toBe(['VIP']);
});

test('a risky customer is not written to, and must be called', function () {
    $account = rcAccount('risky_customer');
    $account->update(['auto_confirmation_enabled' => true, 'confirmation_template_id' => WhatsAppTemplate::withoutGlobalScopes()->where('name', 'order_confirmation')->value('id')]);
    rcOrder($account, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'refused']);

    OrderCreated::dispatch($order = rcOrder($account));

    expect(rcSent())->toBe([])
        ->and($order->fresh()->whatsapp_agent_requested)->toBeTrue()
        ->and($order->fresh()->whatsapp_call_required)->toBe('first');
});

test('a big order is written to but Confirm waits for a call', function () {
    $account = rcAccount('high_value_order', 'order_received');
    OrderCreated::dispatch($order = rcOrder($account, ['total_amount' => 1500]));
    expect(rcSent())->toBe(['order_confirmation']);

    rcTap($account, 'confirm');
    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::NEW)
        ->and($order->fresh()->whatsapp_agent_requested)->toBeTrue()
        ->and(WhatsAppMessage::withoutGlobalScopes()->latest('id')->value('body'))->toContain('finaliser');
});

test('an incomplete address is asked for', function () {
    $account = rcAccount('address_incomplete');
    OrderCreated::dispatch(rcOrder($account, ['customer_address' => '12 rue des Fleurs, Maarif', 'customer_city' => 'Casablanca']));
    expect(rcSent())->toBe([]);

    OrderCreated::dispatch($order = rcOrder($account, ['customer_address' => 'Maarif', 'customer_city' => 'Casablanca']));
    expect(rcSent())->toBe(['address_request'])->and($order->fresh()->whatsapp_agent_requested)->toBeTrue();
});

test('a refused parcel is asked about once, even when it then travels back', function () {
    $account = rcAccount('order_refused');
    $order = rcOrder($account, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'refused']);
    $runner = app(WhatsAppAutomationRunner::class);
    $runner->run($order, WhatsAppAutomationTrigger::RETURNED);
    $runner->run($order, WhatsAppAutomationTrigger::RETURNED);
    expect(rcSent())->toBe(['order_refused']);

    rcTap($account, 'refusal_price', WhatsAppMessage::withoutGlobalScopes()->value('meta_message_id'));
    expect($order->fresh()->whatsapp_tags)->toBe(['Refused: price']);
});

test('a missed delivery alerts the team and the tap reschedules it', function () {
    $account = rcAccount('delivery_failed');
    $order = rcOrder($account, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'delivery_attempt_failed']);
    app(WhatsAppAutomationRunner::class)->run($order, WhatsAppAutomationTrigger::DELIVERY_FAILED);
    rcTap($account, 'tomorrow', WhatsAppMessage::withoutGlobalScopes()->value('meta_message_id'));

    expect(rcSent())->toBe(['delivery_failed'])
        ->and(WhatsAppAlert::withoutGlobalScopes()->orderBy('id')->pluck('reason')->all())->toBe(['automation', 'tomorrow'])
        ->and(WhatsAppAlert::withoutGlobalScopes()->pluck('order_id')->unique()->all())->toBe([$order->id]);
});

test('a slow parcel is only apologised for when nothing moved', function () {
    $account = rcAccount('delivery_delayed');
    $order = rcOrder($account, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'in_transit', 'shipped_at' => now()]);
    app(WhatsAppAutomationRunner::class)->run($order, WhatsAppAutomationTrigger::SHIPMENT_CREATED);

    $this->travel(5)->days();
    $this->travel(1)->minutes();
    app(WhatsAppFlowWalker::class)->resume(WhatsAppScheduledStep::withoutGlobalScopes()->firstOrFail());

    expect(rcSent())->toBe(['delivery_delayed'])->and(WhatsAppAlert::withoutGlobalScopes()->value('reason'))->toBe('delivery_delayed');
});

test('offers never reach a customer who unsubscribed', function () {
    $account = rcAccount('cross_sell', 'order_delivered');
    app(WhatsAppOptoutService::class)->record($account->business_id, '0612345678', CustomerOptout::SOURCE_REPLY);
    app(WhatsAppAutomationRunner::class)->run(rcOrder($account, ['confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'delivered']), WhatsAppAutomationTrigger::DELIVERED);

    $this->travel(9)->days();
    app(WhatsAppFlowWalker::class)->resume(WhatsAppScheduledStep::withoutGlobalScopes()->firstOrFail());
    expect(rcSent())->toBe(['order_delivered']);
});

test('price and delay go to an agent instead of cancelling', function (string $reason) {
    $account = rcAccount();
    $order = rcOrder($account);
    rcWrite($account, ['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => "cancel_reason:{$reason}", 'title' => 'x']]]);

    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::NEW)
        ->and($order->fresh()->whatsapp_agent_requested)->toBeTrue()
        ->and(WhatsAppAlert::withoutGlobalScopes()->value('reason'))->toBe('save_sale');
})->with(['price_too_high', 'delay']);

test('"oui" is answered with buttons, not taken as a confirmation', function () {
    $account = rcAccount('confirm_by_text');
    $order = rcOrder($account, ['reference' => 'EF-9']);
    rcText($account, 'Wakha');

    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::NEW);
    Http::assertSent(fn ($request) => ($request['interactive']['type'] ?? null) === 'button'
        && str_contains($request['interactive']['body']['text'], 'EF-9')
        && $request['interactive']['action']['buttons'][0]['reply']['id'] === 'confirm');

    rcTap($account, 'confirm', WhatsAppMessage::withoutGlobalScopes()->where('direction', 'out')->value('meta_message_id'));
    expect($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::CONFIRMED);
});

test('a new contact is welcomed once and can ask for a person', function () {
    $account = rcAccount('new_contact_welcome', 'price_question');
    rcText($account, 'Salam');
    rcText($account, 'Salam ?');
    expect(WhatsAppMessage::withoutGlobalScopes()->where('direction', 'out')->count())->toBe(1);

    rcTap($account, 'agent');
    expect(WhatsAppAlert::withoutGlobalScopes()->where('reason', 'agent')->first()->pauses_until)->not->toBeNull();

    // The bot stays out until the request is done.
    rcText($account, 'prix ?');
    expect(WhatsAppAutomationRun::withoutGlobalScopes()->count())->toBe(1);

    WhatsAppAlert::withoutGlobalScopes()->update(['resolved_at' => now()]);
    rcText($account, 'prix ?');
    expect(WhatsAppAutomationRun::withoutGlobalScopes()->count())->toBe(2);
});

test('photos, locations, closed hours and open questions each have their answer', function () {
    $account = rcAccount('voice_or_image_received', 'location_received', 'customer_question', 'outside_hours', 'where_is_my_order');
    $order = rcOrder($account, ['courier_tracking_number' => 'TRK1']);
    $last = fn (): ?string => WhatsAppAutomationRun::withoutGlobalScopes()->latest('id')->first()?->automation()->withoutGlobalScopes()->first()->recipe;

    rcWrite($account, ['type' => 'audio', 'audio' => ['id' => 'm1']]);
    expect($last())->toBe('voice_or_image_received');

    rcWrite($account, ['type' => 'location', 'location' => ['latitude' => 33.58, 'longitude' => -7.6]]);
    expect($last())->toBe('location_received')
        ->and($order->fresh()->whatsapp_location)->toBe('33.58,-7.6')
        ->and($order->fresh()->getRawOriginal('whatsapp_location'))->not->toContain('33.58')
        ->and(WhatsAppMessage::withoutGlobalScopes()->where('type', 'location')->value('body'))->toBeNull();

    rcText($account, 'Est-ce que le tissu est en coton ?');
    expect($last())->toBe('customer_question');

    $account->update(['quiet_start' => now('Africa/Casablanca')->subHour()->format('H:i'), 'quiet_end' => now('Africa/Casablanca')->addHour()->format('H:i')]);
    rcText($account, 'Allo ?');
    expect($last())->toBe('outside_hours');

    rcText($account, 'où est ma commande');
    expect($last())->toBe('where_is_my_order')
        ->and(WhatsAppMessage::withoutGlobalScopes()->latest('id')->value('body'))->toContain('TRK1');
});

test('requests are listed and closed inside the business only', function () {
    $account = rcAccount('complaint_received');
    $order = rcOrder($account);
    rcText($account, 'produit cassé');
    $alert = WhatsAppAlert::withoutGlobalScopes()->firstOrFail();
    expect($order->fresh()->whatsapp_tags)->toBe(['Complaint'])->and($alert->getRawOriginal('message'))->not->toContain('cass');

    $this->actingAs($stranger = makeBusinessUser())->post(route('whatsapp.requests.resolve', $alert->id))->assertNotFound();
    expect($stranger->business_id)->not->toBe($account->business_id);

    $owner = User::where('business_id', $account->business_id)->first();
    $this->actingAs($owner)->get(route('whatsapp.requests.index'))->assertInertia(fn ($page) => $page
        ->component('whatsapp/requests')->has('alerts', 1)->where('alerts.0.message', 'produit cassé')->where('alerts.0.phone', '0612345678'));
    $this->actingAs($owner)->post(route('whatsapp.requests.resolve', $alert->id))->assertRedirect();
    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

test('all drafts go to Meta in one click and the gallery knows what is installed', function () {
    $account = rcAccount();
    WhatsAppTemplate::withoutGlobalScopes()->update(['status' => 'draft']);
    WhatsAppTemplate::withoutGlobalScopes()->where('name', 'order_shipped')->update(['status' => 'pending']);
    $owner = User::where('business_id', $account->business_id)->first();

    $this->actingAs($owner)->get(route('whatsapp.automations.gallery'))->assertInertia(fn ($page) => $page->has('recipes', 32)->has('installed.order_received'));
    $this->actingAs($owner)->get(route('whatsapp.automations.create', ['recipe' => 'evening']))->assertInertia(fn ($page) => $page->where('recipe.key', 'evening'));

    Queue::fake();
    $this->actingAs($owner)->post(route('whatsapp.templates.submit-all'), ['whatsapp_account_id' => $account->id])->assertRedirect();
    Queue::assertPushed(SubmitWhatsAppTemplateJob::class, 14);
});
