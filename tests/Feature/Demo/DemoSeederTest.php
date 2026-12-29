<?php

use App\Enums\EcomPlatform;
use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Enums\OrderSource;
use App\Enums\StoreConnectionStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Models\Business;
use App\Models\CourierSettlement;
use App\Models\CourierTrackingEvent;
use App\Models\DeleveryCourrierCity;
use App\Models\DeliveryAccount;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\DemoWhatsAppClient;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use App\Services\Operations\Orders\OrderService;
use App\Services\Operations\Orders\OrderSyncService;
use App\Services\Operations\Products\ProductSyncService;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use App\Support\DemoAccess;
use Database\Seeders\FakerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Http::preventStrayRequests();
});

test('it builds an online business, a manual one and one that does both', function () {
    $this->seed(FakerSeeder::class);

    $kinds = Business::orderBy('id')->get()->mapWithKeys(fn (Business $b) => [
        $b->slug => Store::where('business_id', $b->id)->get()
            ->map(fn (Store $s) => $s->connection_status === StoreConnectionStatus::MANUAL ? 'manual' : 'online')->unique()->sort()->values()->all(),
    ]);

    expect($kinds->all())->toBe(['atlas-bazar' => ['online'], 'souk-lbaraka' => ['manual'], 'dar-yasmine' => ['manual', 'online']]);

    // Orders come from where their store sells.
    $platforms = array_column(EcomPlatform::cases(), 'value');
    $channels = array_column(OrderSource::cases(), 'value');

    foreach (Store::with('orders')->get() as $store) {
        expect($store->orders)->not->toBeEmpty()
            ->and($store->orders->pluck('source_platform')->diff($store->connection_status === StoreConnectionStatus::MANUAL ? $channels : $platforms))->toBeEmpty();
    }

    // Every photo and logo is really there.
    foreach (ProductImage::all()->map->path->concat(Store::pluck('logo_url'))->concat(Business::all()->map->logo)->concat(Product::all()->map->thumbnail)->unique() as $url) {
        Storage::disk('public')->assertExists(str_replace('/storage/', '', $url));
    }

    // Nothing is dated in the future, and each trail ends where the order stands.
    expect(Order::max('ordered_at'))->toBeLessThanOrEqual(now()->toDateTimeString())
        ->and(Order::where('ordered_at', '>=', now()->subDays(3))->count())->toBeGreaterThan(20)
        ->and(OrderStatusEvent::where('created_at', '>', now())->count())->toBe(0)
        ->and(WhatsAppMessage::where('created_at', '>', now())->count())->toBe(0);

    foreach (Order::with('statusEvents')->get() as $order) {
        $events = $order->statusEvents->sortBy('id')->values();

        expect($events->last()->to_status)->toBe($order->delivery_status->value ?? $order->confirmation_status->value)
            ->and($events->pluck('created_at')->map->getTimestamp()->all())->toBe($events->pluck('created_at')->map->getTimestamp()->sort()->values()->all());
    }

    // Automations are on, past months are paid, and the parcels' ends and
    // their messages are spread over time rather than all dated now.
    expect(WhatsAppAutomation::where('is_active', true)->count())->toBe(33)
        ->and(CourierSettlement::where('status', 'reconciled')->count())->toBeGreaterThan(3)
        ->and(Order::where('delivery_status', 'delivered')->where('updated_at', '<', now()->subDays(7))->count())->toBeGreaterThan(200)
        ->and(WhatsAppMessage::where('created_at', '>=', now()->subMinutes(3))->count())->toBeLessThan(20);

    expect(Order::where('is_test', true)->whereNotNull('delivery_status')->count())->toBe(0)
        ->and(CourierTrackingEvent::count())->toBeGreaterThan(500)
        ->and(Product::whereNull('stock_cached')->count())->toBe(0)
        ->and(WhatsAppChat::where('unread_count', '>', 0)->count())->toBeGreaterThanOrEqual(9);
});

test('running it again replaces the demo and leaves other businesses alone', function () {
    $mine = Business::factory()->create(['name' => 'My shop']);
    $order = Order::factory()->create(['business_id' => $mine->id]);

    $this->seed(FakerSeeder::class);
    $first = Business::where('slug', 'dar-yasmine')->value('id');
    $this->seed(FakerSeeder::class);

    expect(Business::count())->toBe(4)
        ->and(Business::where('slug', 'dar-yasmine')->value('id'))->not->toBe($first)
        ->and(Order::whereNull('business_id')->count())->toBe(0)
        ->and($order->fresh())->not->toBeNull();
});

test('it never takes over a business it did not make', function () {
    Business::factory()->create(['slug' => 'atlas-bazar']);

    expect(fn () => $this->seed(FakerSeeder::class))->toThrow(RuntimeException::class)
        ->and(Business::count())->toBe(1);
});

test('outside a developer machine it needs a password for the demo logins', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('db:seed', ['--class' => FakerSeeder::class, '--force' => true])->expectsOutputToContain('DEMO_PASSWORD');
    expect(Business::count())->toBe(0);
});

test('a real number linked to a demo business is removed only after a yes', function () {
    $business = Business::factory()->create(['slug' => 'atlas-bazar']);
    User::factory()->create(['business_id' => $business->id, 'email' => 'admin@email.com']);
    WhatsAppAccount::create(['business_id' => $business->id, 'waba_id' => '1', 'phone_number_id' => '2', 'display_phone_number' => '+212 600', 'access_token' => 'real-token']);

    $question = 'A real WhatsApp number (+212 600) is linked to a demo business. It will be removed with its templates and messages, and must be linked again. Continue?';

    $this->artisan('db:seed', ['--class' => FakerSeeder::class])->expectsConfirmation($question, 'no');
    expect($business->fresh())->not->toBeNull()->and(Business::count())->toBe(1);
});

test('demo parcels, messages and syncs succeed without leaving the server', function () {
    $this->seed(FakerSeeder::class);
    $business = Business::where('slug', 'atlas-bazar')->firstOrFail();
    $admin = User::where('email', 'admin@email.com')->firstOrFail();

    // A parcel.
    $account = DeliveryAccount::where('business_id', $business->id)->firstOrFail();
    $city = DeleveryCourrierCity::create(['courrier_id' => $account->courier_id, 'external_courrier_id' => '1', 'name' => 'Casablanca']);
    $order = Order::factory()->create(['business_id' => $business->id, 'confirmation_status' => OrderConfirmationStatus::CONFIRMED, 'delivery_status' => null, 'is_test' => false]);

    app(OrderService::class)->createShipment($order, $admin, [
        'delivery_account_id' => $account->id, 'city_id' => $city->id, 'customer_name' => 'Hicham', 'customer_phone' => '0612345678',
        'customer_address' => 'Maârif', 'total_amount' => 149,
    ]);

    expect($order->fresh())
        ->courier_tracking_number->toStartWith('DM')
        ->delivery_status->toBe(OrderDeliveryStatus::AWAITING_PICKUP);

    $moving = Order::where('is_delivery_active', true)->pluck('delivery_status', 'id')->all();
    $this->artisan('orders:sync-delivery-statuses')->assertSuccessful();
    expect(Order::where('is_delivery_active', true)->pluck('delivery_status', 'id')->all())->toEqual($moving);

    // A message, and a template sent for review.
    $number = WhatsAppAccount::where('business_id', $business->id)->firstOrFail();
    $message = app(WhatsAppMessenger::class)->sendText($number, null, '0612345678', 'Bonjour');
    expect($message->status)->toBe(WhatsAppMessageStatus::SENT)->and($message->meta_message_id)->toStartWith('wamid.demo.');

    $draft = WhatsAppTemplate::where('whatsapp_account_id', $number->id)->where('name', 'vip_confirmation')->firstOrFail();
    $this->actingAs($admin)->post(route('whatsapp.templates.submit', $draft))->assertRedirect();
    expect($draft->fresh()->isApproved())->toBeTrue();

    // A store.
    $store = Store::where('business_id', $business->id)->firstOrFail();
    expect(app(ProductSyncService::class)->syncStore($store))->toBe(0)
        ->and(app(OrderSyncService::class)->syncStore($store))->toBe(0);
});

test('only the demo credential is simulated', function () {
    expect(WhatsAppCloudClient::forToken(DemoAccess::credential()))->toBeInstanceOf(DemoWhatsAppClient::class)
        ->and(WhatsAppCloudClient::forToken('demo-guess'))->not->toBeInstanceOf(DemoWhatsAppClient::class)
        ->and(DemoAccess::matches(null))->toBeFalse();
});
