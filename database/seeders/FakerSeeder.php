<?php

namespace Database\Seeders;

use App\Enums\BusinessStatus;
use App\Enums\CommissionAmountType;
use App\Enums\CommissionPaymentMode;
use App\Enums\Courier;
use App\Enums\DeliveryAccountStatus;
use App\Enums\EcomPlatform;
use App\Enums\OrderCancelReason;
use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Enums\OrderReturnReason;
use App\Enums\OrderSource;
use App\Enums\PerformanceMetric;
use App\Enums\PerformanceTargetPeriod;
use App\Enums\SalaryPeriod;
use App\Enums\StoreConnectionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AgentScope;
use App\Models\Business;
use App\Models\CommissionLedgerEntry;
use App\Models\CommissionRule;
use App\Models\Conversation;
use App\Models\CourierSettlement;
use App\Models\CourierTrackingEvent;
use App\Models\Customer;
use App\Models\CustomerBlacklistEntry;
use App\Models\DailyStatsReason;
use App\Models\DeliveryAccount;
use App\Models\DeliveryCashSettlement;
use App\Models\DeliveryCourrier;
use App\Models\EcommercePlatform;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusEvent;
use App\Models\PerformanceTarget;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Services\Operations\Couriers\DemoCourierService;
use App\Services\Operations\Orders\OrderCodeGenerator;
use App\Support\DemoAccess;
use Carbon\CarbonInterface;
use Database\Seeders\Support\DemoCatalogue;
use Database\Seeders\Support\DemoWhatsApp;
use Database\Seeders\Support\MoroccanData;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The demo data: three businesses full enough to film, screenshot and test
 * every page. Orders run over the last 90 days up to the minute it is run,
 * so running it again brings every date up to today.
 *
 *  - Atlas Bazar sells online only: a Shopify and a YouCan store;
 *  - Souk Lbaraka has no online shop: two manual stores, every order typed
 *    in from WhatsApp, Instagram, Facebook, TikTok or a phone call;
 *  - Dar Yasmine does both: Shopify and WooCommerce plus a manual store.
 *
 * Each has its own team, catalogue with photos, customers, couriers,
 * delivery guys, money, messages and WhatsApp number. Customers are
 * invented. Stores, couriers and WhatsApp carry the DemoAccess credential:
 * they answer like the real ones, but nothing leaves the server.
 *
 * Running it again removes these three businesses and builds them afresh;
 * no other business is touched. It uses neither Faker nor factories, so it
 * also works on a server installed without the dev packages. There, choose
 * the password of the demo logins (it is what allows the seeder to run):
 *
 *   DEMO_PASSWORD='...' php artisan db:seed --class=FakerSeeder --force
 */
class FakerSeeder extends Seeder
{
    use WithoutModelEvents;

    private User $admin;

    /** @var list<User> */
    private array $agents = [];

    /** @var array<int, User> */
    private array $fulfilmentAgents = [];

    /** @var array<int, User> keyed by delivery city */
    private array $deliveryGuys = [];

    /** @var array<int, float> delivery guy id => his pay per delivered parcel */
    private array $deliveryGuyRates = [];

    /** @var list<Store> */
    private array $stores = [];

    /** @var array<int, DeliveryAccount> */
    private array $deliveryAccounts = [];

    /** @var array<int, Product> */
    private array $products = [];

    /** @var array<int, array<int, array{variant: ProductVariant, value: string}>> keyed by product id */
    private array $variantsByProduct = [];

    /** @var list<Customer> */
    private array $customers = [];

    /** @var list<Customer> */
    private array $loyalCustomers = [];

    /** @var list<Customer> */
    private array $blacklistedCustomers = [];

    /** @var array<string, mixed> the business being seeded, from businesses() */
    private array $profile = [];

    /** @var list<string> names already given to a staff member, across every business, so logins never collide */
    private array $usedNames = [];

    /** Password of every demo login. */
    private string $password = 'password';

    public function run(): void
    {
        $password = (string) getenv('DEMO_PASSWORD');

        if ($password !== '') {
            $this->password = $password;
        } elseif (! app()->environment('local', 'testing')) {
            $this->command->error("Choose the password of the demo logins first: DEMO_PASSWORD='...' php artisan db:seed --class=FakerSeeder --force");

            return;
        }

        $profiles = $this->businesses();

        if (! $this->removePrevious($profiles)) {
            $this->command->warn('Nothing was changed.');

            return;
        }

        // The platforms and the couriers, plus the super admin on a
        // developer machine: all harmless when db:seed already ran.
        $this->call([SuperAdminSeeder::class, EcommercePlatformSeeder::class, DeliveryCourrierSeeder::class]);
        $this->publishAssets();

        // Every fixed login name is reserved up front, so a generated
        // colleague in one business can never take another's name/email.
        foreach ($profiles as $profile) {
            foreach ($profile['logins'] as [, $name]) {
                $this->usedNames[] = $name;
            }
        }

        foreach ($profiles as $profile) {
            $this->resetState($profile);
            DB::transaction(fn () => $this->seedBusiness());
            $this->command->info("{$profile['name']}: {$profile['orders']} orders, login {$profile['logins']['admin'][0]}");
        }
    }

    /**
     * Make room: the demo businesses of an earlier run go, with everything
     * in them. A business that only shares a name is never touched, and one
     * a real WhatsApp number was linked to is removed only after a yes.
     *
     * @param  list<array<string, mixed>>  $profiles
     */
    private function removePrevious(array $profiles): bool
    {
        $old = collect($profiles)->map(function (array $profile): ?Business {
            $business = Business::where('slug', $profile['slug'])->first();
            $owner = User::withoutGlobalScopes()->where('email', $profile['logins']['admin'][0])->first();

            if ($business?->id !== $owner?->business_id) {
                throw new RuntimeException("The slug [{$profile['slug']}] or the login [{$profile['logins']['admin'][0]}] belongs to a business this seeder did not make.");
            }

            return $business;
        })->filter();

        $real = WhatsAppAccount::withoutGlobalScopes()->whereIn('business_id', $old->pluck('id'))->get()
            ->reject(fn (WhatsAppAccount $account): bool => DemoAccess::matches($account->access_token));

        if ($real->isNotEmpty() && ! $this->command->confirm(
            'A real WhatsApp number ('.$real->pluck('display_phone_number')->implode(', ').') is linked to a demo business. It will be removed with its templates and messages, and must be linked again. Continue?',
        )) {
            return false;
        }

        foreach ($old as $business) {
            DB::transaction(function () use ($business): void {
                // orders.business_id is set to null on delete, so they go first.
                DB::table('orders')->where('business_id', $business->id)->delete();
                $business->delete();
            });
        }

        return true;
    }

    /** Product photos and logos, where uploaded files live. */
    private function publishAssets(): void
    {
        foreach (['products', 'logos'] as $folder) {
            foreach (glob(database_path("seeders/assets/{$folder}/*")) ?: [] as $file) {
                Storage::disk('public')->put("demo/{$folder}/".basename($file), (string) file_get_contents($file));
            }
        }
    }

    /** One business, start to finish, from the current profile. */
    private function seedBusiness(): void
    {
        $business = Business::create([
            'name' => $this->profile['name'],
            'slug' => $this->profile['slug'],
            'status' => BusinessStatus::ACTIVE,
            'logo' => "demo/logos/{$this->profile['slug']}.png",
            ...$this->profile['details'],
        ]);
        $business->forceFill(['created_at' => now()->subMonths(5)])->save();

        $this->seedUsers($business);
        $this->seedStores($business);
        $this->seedDeliveryAccounts($business);
        $this->seedProducts($business);
        $this->seedCustomers($business);
        $this->seedAgentScopes($business);
        $this->seedOrders($business);
        $this->refreshCustomerCounts();
        $this->seedCommissions($business);
        $this->seedDeliveryGuyPay($business);
        $this->seedCourierSettlements($business);
        $this->seedPerformanceTargets($business);
        $this->seedDailyStatsSummary($business);
        $this->seedDailyStatsReasons($business);
        $this->seedTeamMessages($business);
        app(DemoWhatsApp::class)->seed($business, $this->admin, $this->agents);
    }

    /**
     * The demo businesses.
     *
     * @return list<array<string, mixed>>
     */
    private function businesses(): array
    {
        return [
            [
                'name' => 'Atlas Bazar',
                'slug' => 'atlas-bazar',
                'details' => ['legal_name' => 'Atlas Bazar SARL', 'ice' => '000000000000011', 'rc' => '000011', 'if_number' => '00000011', 'email' => 'contact@atlas-beauty.ma', 'phone' => '0520000011', 'address' => 'Boulevard Zerktouni, Maârif', 'city' => 'Casablanca'],
                'logins' => [
                    'admin' => ['admin@email.com', 'Karim Benjelloun', false],
                    'agent' => ['agent@email.com', 'Salma Idrissi', true],
                    'fulfilment' => ['fulfilment@email.com', 'Ayoub Ouazzani', false],
                    'delivery' => ['delivery@email.com', 'Abdelilah Chraibi', false],
                ],
                // city => pay per delivered parcel; the first one gets the fixed login.
                'delivery_cities' => ['Casablanca' => 25, 'Rabat' => 25, 'Marrakech' => 20],
                // logo => name, platform (null: a manual store), domain, share of orders.
                'stores' => [
                    'atlas-beauty' => ['Atlas Beauty', EcomPlatform::SHOPIFY, 'atlas-beauty.ma', 58],
                    'atlas-gadget' => ['Atlas Gadget', EcomPlatform::YOUCAN, 'atlasgadget.ma', 42],
                ],
                'couriers' => [Courier::COLIIX, Courier::HAVANA],
                'sku_prefix' => 'AB',
                'customers' => 230,
                'orders' => 420,
            ],
            [
                'name' => 'Souk Lbaraka',
                'slug' => 'souk-lbaraka',
                'details' => ['legal_name' => 'Souk Lbaraka SARL AU', 'ice' => '000000000000022', 'rc' => '000022', 'if_number' => '00000022', 'phone' => '0520000022', 'address' => 'Avenue Hassan II, Saïss', 'city' => 'Fès'],
                'logins' => [
                    'admin' => ['admin2@email.com', 'Nadia Berrada', true],
                    'agent' => ['agent2@email.com', 'Imane Tahiri', true],
                    'fulfilment' => ['fulfilment2@email.com', 'Omar Skalli', false],
                    'delivery' => ['delivery2@email.com', 'Rachid Amzil', false],
                ],
                'delivery_cities' => ['Casablanca' => 25, 'Fès' => 20, 'Tanger' => 22],
                'stores' => [
                    'lbaraka-style' => ['Lbaraka Style', null, null, 60],
                    'lbaraka-maison' => ['Lbaraka Maison', null, null, 40],
                ],
                'couriers' => [Courier::OZONEXPRESS],
                'sku_prefix' => 'SL',
                'customers' => 180,
                'orders' => 300,
            ],
            [
                'name' => 'Dar Yasmine',
                'slug' => 'dar-yasmine',
                'details' => ['legal_name' => 'Dar Yasmine SARL', 'ice' => '000000000000033', 'rc' => '000033', 'if_number' => '00000033', 'email' => 'contact@yasmine-home.ma', 'phone' => '0520000033', 'address' => 'Avenue Mohammed V, Guéliz', 'city' => 'Marrakech'],
                'logins' => [
                    'admin' => ['admin3@email.com', 'Yasmine Lahlou', true],
                    'agent' => ['agent3@email.com', 'Hajar Bennani', true],
                    'fulfilment' => ['fulfilment3@email.com', 'Hamza Filali', false],
                    'delivery' => ['delivery3@email.com', 'Said Moussaoui', false],
                ],
                'delivery_cities' => ['Marrakech' => 20, 'Casablanca' => 25, 'Agadir' => 22],
                'stores' => [
                    'yasmine-home' => ['Yasmine Home', EcomPlatform::SHOPIFY, 'yasmine-home.ma', 40],
                    'yasmine-fit' => ['Yasmine Fit', EcomPlatform::WOOCOMMERCE, 'yasminefit.ma', 32],
                    'yasmine-boutique' => ['Boutique Yasmine', null, null, 28],
                ],
                'couriers' => [Courier::OZONEXPRESS, Courier::COLIIX],
                'sku_prefix' => 'DY',
                'customers' => 250,
                'orders' => 460,
            ],
        ];
    }

    /**
     * Start a business from a clean slate: nothing carries over from the previous one.
     *
     * @param  array<string, mixed>  $profile
     */
    private function resetState(array $profile): void
    {
        $this->profile = $profile;
        $this->agents = [];
        $this->fulfilmentAgents = [];
        $this->deliveryGuys = [];
        $this->deliveryGuyRates = [];
        $this->stores = [];
        $this->deliveryAccounts = [];
        $this->products = [];
        $this->variantsByProduct = [];
        $this->customers = [];
        $this->loyalCustomers = [];
        $this->blacklistedCustomers = [];
    }

    /**
     * The business's fixed logins (see businesses()) plus a few colleagues so team reports have variety.
     */
    private function seedUsers(Business $business): void
    {
        $faces = ['female' => range(10, 30), 'male' => range(1, 19)];
        shuffle($faces['female']);
        shuffle($faces['male']);

        $staff = function (array $login, UserRole $role, array $extra = []) use ($business, &$faces): User {
            [$email, $name, $female] = $login;
            $sex = $female ? 'female' : 'male';

            $user = (new User)->forceFill([
                'business_id' => $business->id,
                'name' => $name,
                'email' => $email,
                'phone' => MoroccanData::phone(),
                'password' => $this->password,
                'role' => $role,
                'status' => UserStatus::ACTIVE,
                'avatar' => "assets/images/avatars/{$sex}_".array_pop($faces[$sex]).'.png',
                'email_verified_at' => now(),
                'last_login_at' => now()->subMinutes(rand(5, 900)),
                'created_at' => now()->subMonths(4)->subDays(rand(0, 20)),
                ...$extra,
            ]);
            $user->save();

            return $user;
        };

        $colleague = function (bool $female): array {
            do {
                $person = MoroccanData::person($female);
            } while (in_array($person['name'], $this->usedNames, true));

            $this->usedNames[] = $person['name'];

            return $person;
        };

        $login = $this->profile['logins'];

        $this->admin = $staff($login['admin'], UserRole::ADMIN);

        // Five confirmation agents, all women — the fixed login plus four
        // generated colleagues, as the real call centers are staffed.
        $this->agents[] = $staff($login['agent'], UserRole::CONFIRMATION_AGENT);

        for ($i = 0; $i < 4; $i++) {
            $person = $colleague(true);
            $this->agents[] = $staff([MoroccanData::staffEmail($person), $person['name'], true], UserRole::CONFIRMATION_AGENT);
        }

        $this->fulfilmentAgents[] = $staff($login['fulfilment'], UserRole::FULFILMENT_AGENT);
        $person = $colleague(false);
        $this->fulfilmentAgents[] = $staff([MoroccanData::staffEmail($person), $person['name'], false], UserRole::FULFILMENT_AGENT);

        // Our own delivery guys, one per city we deliver ourselves.
        $first = true;

        foreach ($this->profile['delivery_cities'] as $city => $rate) {
            [$email, $name] = $first ? $login['delivery'] : [null, null];
            $first = false;

            if ($name === null) {
                $person = $colleague(false);
                [$email, $name] = [MoroccanData::staffEmail($person), $person['name']];
            }

            $guy = $staff([$email, $name, false], UserRole::DELIVERY_GUY, ['delivery_city' => $city]);
            $this->deliveryGuys[$city] = $guy;
            $this->deliveryGuyRates[$guy->id] = (float) $rate;
        }
    }

    private function seedStores(Business $business): void
    {
        foreach ($this->profile['stores'] as $logo => [$name, $platform, $domain]) {
            $this->stores[] = $store = Store::create([
                'business_id' => $business->id,
                'platform_id' => EcommercePlatform::where('slug', $platform->value ?? 'manual')->valueOrFail('id'),
                'name' => $name,
                'slug' => Str::slug($name),
                'domain' => $domain,
                'logo_url' => "/storage/demo/logos/{$logo}.png",
                'description' => $platform === null
                    ? 'Commandes reçues sur WhatsApp, Instagram et par téléphone.'
                    : 'Boutique en ligne, paiement à la livraison partout au Maroc.',
                'external_store_id' => $platform === null ? null : "demo-{$business->id}-{$logo}",
                'api_credentials' => $platform === null ? '[]' : DemoAccess::credential(),
                'connection_status' => $platform === null ? StoreConnectionStatus::MANUAL : StoreConnectionStatus::CONNECTED,
                'last_synced_at' => $platform === null ? null : now()->subMinutes(rand(2, 25)),
            ]);
            $store->forceFill(['created_at' => now()->subMonths(4)])->save();
        }
    }

    private function seedDeliveryAccounts(Business $business): void
    {
        // Only the couriers this business actually works with (see
        // businesses()), so every parcel, settlement and report stays on
        // the brand's own carriers.
        $slugs = array_map(fn (Courier $courier) => $courier->value, $this->profile['couriers']);
        $couriers = DeliveryCourrier::whereIn('slug', $slugs)->get()->values();

        foreach ($couriers as $i => $courier) {
            $this->deliveryAccounts[] = DeliveryAccount::create([
                'business_id' => $business->id,
                'courier_id' => $courier->id,
                'label' => $courier->name.' - Compte principal',
                'api_credentials' => DemoAccess::credential(),
                'is_default' => $i === 0,
                'status' => DeliveryAccountStatus::ACTIVE,
            ]);
        }
    }

    private function seedProducts(Business $business): void
    {
        $n = 0;

        foreach (array_keys($this->profile['stores']) as $s => $logo) {
            foreach (DemoCatalogue::products((string) $logo) as $item) {
                $this->seedProduct($business, $this->stores[$s], ++$n, $item);
            }
        }

        $this->seedProduct($business, $this->stores[0], ++$n, ['Produit Test - Échantillon', 10, ['savon-emballe-2'], 'Pour essayer une commande.'], true);

        // Model events are off while seeding, so the cached totals are not
        // kept by themselves.
        Product::refreshStockCache(...array_map(fn (Product $p): int => $p->id, $this->products));
    }

    /**
     * @param  array{0: string, 1: int, 2: list<string>, 3: string, 4?: array{0: string, 1: list<string>}}  $item
     */
    private function seedProduct(Business $business, Store $store, int $n, array $item, bool $isTest = false): void
    {
        [$name, $price, $photos, $description] = $item;
        $axis = $item[4] ?? null;
        $synced = $store->connection_status === StoreConnectionStatus::CONNECTED;
        $image = fn (string $photo): string => "demo/products/{$photo}.webp";
        // A few products are running out: that is what the stock alerts are for.
        $stock = fn (): int => rand(1, 100) <= 12 ? rand(0, 8) : rand(25, 140);

        $product = Product::create([
            'business_id' => $business->id,
            'store_id' => $store->id,
            'external_product_id' => $synced ? (string) (7100000 + $n) : null,
            'name' => $name,
            'sku' => $this->profile['sku_prefix'].'-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'description' => $description.' Livraison partout au Maroc, paiement à la réception.',
            'price' => $price,
            'inventory_quantity' => $stock(),
            'thumbnail' => $image($photos[0]),
            'status' => true,
            'is_active' => true,
            'is_test' => $isTest,
        ]);
        $product->forceFill(['created_at' => now()->subMonths(4)])->save();

        $this->products[] = $product;

        foreach ($photos as $position => $photo) {
            $product->images()->create(['business_id' => $business->id, 'path' => $image($photo), 'position' => $position]);
        }

        if ($axis === null) {
            return;
        }

        [$axisName, $values] = $axis;

        $option = ProductOption::create(['business_id' => $business->id, 'product_id' => $product->id, 'name' => $axisName, 'position' => 0]);

        foreach ($values as $position => $value) {
            $optionValue = ProductOptionValue::create([
                'business_id' => $business->id,
                'product_option_id' => $option->id,
                'value' => $value,
                'position' => $position,
            ]);

            $variant = ProductVariant::create([
                'business_id' => $business->id,
                'product_id' => $product->id,
                'external_variant_id' => $synced ? (string) (100000 + $product->id * 10 + $position) : null,
                'sku' => $product->sku.'-'.($position + 1),
                'image' => $image($photos[0]),
                'price' => $price,
                'inventory_quantity' => rand(4, 60),
                'is_available' => true,
                'position' => $position,
            ]);

            $variant->optionValues()->attach($optionValue->id);
            $this->variantsByProduct[$product->id][] = ['variant' => $variant, 'value' => $value];

            $variant->stockMovements()->create([
                'business_id' => $business->id,
                'type' => 'restock',
                'quantity_change' => $variant->inventory_quantity,
                'note' => 'Stock initial',
            ]);
        }
    }

    /**
     * The people who order. Built first so orders reuse them: a real shop
     * sees the same phone number come back, and some numbers are known
     * troublemakers.
     */
    private function seedCustomers(Business $business): void
    {
        $makeCustomer = function () use ($business): Customer {
            $phone = MoroccanData::phone();
            $city = MoroccanData::city();

            return Customer::create([
                'business_id' => $business->id,
                'name' => MoroccanData::name(),
                'phone' => $phone,
                'phone_hash' => hash('sha256', $phone),
                'address' => MoroccanData::address($city),
                'city' => $city,
            ]);
        };

        for ($i = 0; $i < $this->profile['customers']; $i++) {
            $this->customers[] = $makeCustomer();
        }

        $this->loyalCustomers = array_slice($this->customers, 0, 15);

        $reasons = ['Refus répétés à la livraison', 'Commandes fausses', 'Fraude suspectée', 'Comportement insultant', 'Numéro injoignable à chaque fois'];

        for ($i = 0; $i < 8; $i++) {
            $customer = $makeCustomer();
            $customer->update(['is_blacklisted' => true]);
            $this->blacklistedCustomers[] = $customer;

            CustomerBlacklistEntry::create([
                'business_id' => $business->id,
                'phone_hash' => $customer->phone_hash,
                'phone_encrypted' => $customer->phone,
                'reason' => MoroccanData::pick($reasons),
                'added_by_user_id' => $this->agents[0]->id,
            ]);
        }
    }

    private function seedAgentScopes(Business $business): void
    {
        // First confirmation agent scoped to a couple of stores; others unscoped (see all).
        foreach (array_slice($this->stores, 0, 2) as $store) {
            AgentScope::create([
                'business_id' => $business->id,
                'user_id' => $this->agents[0]->id,
                'store_id' => $store->id,
            ]);
        }
    }

    private function seedOrders(Business $business): void
    {
        $now = Carbon::now();
        $totalOrders = $this->profile['orders'];
        $codes = app(OrderCodeGenerator::class);

        // Orders still being called are recent; an order from last month
        // has long been confirmed, cancelled or given up on.
        $recentConfirmation = [
            OrderConfirmationStatus::SUBMITTED_TO_COURIER->value => 40,
            OrderConfirmationStatus::CONFIRMED->value => 8,
            OrderConfirmationStatus::CANCELLED->value => 10,
            OrderConfirmationStatus::NEW->value => 10,
            OrderConfirmationStatus::ASSIGNED->value => 8,
            OrderConfirmationStatus::NO_ANSWER->value => 8,
            OrderConfirmationStatus::CALLBACK->value => 5,
            OrderConfirmationStatus::VOICEMAIL->value => 3,
            OrderConfirmationStatus::BUSY->value => 3,
            OrderConfirmationStatus::WHATSAPP_SENT->value => 3,
            OrderConfirmationStatus::FAKE->value => 1,
            OrderConfirmationStatus::CONFIRMED_FOLLOWUP->value => 1,
        ];

        $oldConfirmation = [
            OrderConfirmationStatus::SUBMITTED_TO_COURIER->value => 74,
            OrderConfirmationStatus::CANCELLED->value => 16,
            OrderConfirmationStatus::FAKE->value => 4,
            OrderConfirmationStatus::NO_ANSWER->value => 6,
        ];

        // Minutes old: nobody could have shipped it yet.
        $freshConfirmation = [
            OrderConfirmationStatus::NEW->value => 45,
            OrderConfirmationStatus::ASSIGNED->value => 25,
            OrderConfirmationStatus::NO_ANSWER->value => 12,
            OrderConfirmationStatus::CONFIRMED->value => 18,
        ];

        // UC-25: a test order never goes to a courier.
        $testConfirmation = [
            OrderConfirmationStatus::TEST_COMPLETED->value => 80,
            OrderConfirmationStatus::ASSIGNED->value => 20,
        ];

        // A known troublemaker rarely makes it to the door.
        $blacklistedConfirmation = [
            OrderConfirmationStatus::FAKE->value => 40,
            OrderConfirmationStatus::CANCELLED->value => 30,
            OrderConfirmationStatus::NO_ANSWER->value => 30,
        ];

        // Manual orders: how they reached us.
        $channels = [
            OrderSource::WHATSAPP->value => 40,
            OrderSource::INSTAGRAM->value => 20,
            OrderSource::FACEBOOK->value => 15,
            OrderSource::TIKTOK->value => 12,
            OrderSource::PHONE_CALL->value => 10,
            OrderSource::OTHER->value => 3,
        ];

        // People order in the evening, after work.
        $hours = [8 => 1, 9 => 2, 10 => 4, 11 => 5, 12 => 5, 13 => 6, 14 => 6, 15 => 5, 16 => 5, 17 => 6, 18 => 7, 19 => 8, 20 => 10, 21 => 10, 22 => 8, 23 => 5, 0 => 2];

        $storeShares = array_column(array_values($this->profile['stores']), 3);

        for ($i = 0; $i < $totalOrders; $i++) {
            // Half spread evenly, half growing towards today: a shop that
            // is doing better every week.
            $daysAgo = rand(0, 1) === 0 ? rand(0, 89) : (int) floor(90 * (1 - sqrt(mt_rand() / mt_getrandmax())));
            $daysAgo = MoroccanData::chance(7) ? rand(0, 1) : min($daysAgo, 89);
            $orderedAt = $now->copy()->subDays($daysAgo)->setTime((int) $this->weightedRandom($hours), rand(0, 59), rand(0, 59));

            if ($orderedAt->greaterThan($now)) {
                $orderedAt = $now->copy()->subMinutes(rand(5, 120));
            }

            $customer = $this->pickCustomer();
            $isBlacklisted = (bool) $customer->is_blacklisted;

            // An online store's orders arrive by themselves; a manual
            // store's are typed in, with the channel the customer used.
            $store = $this->stores[(int) $this->weightedRandom($storeShares)];
            $fromStore = $store->connection_status === StoreConnectionStatus::CONNECTED;
            $agent = MoroccanData::pick($this->agents);
            $isTest = MoroccanData::chance(1);

            $confirmationStatus = $this->weightedRandom(match (true) {
                $isTest => $testConfirmation,
                $isBlacklisted => $blacklistedConfirmation,
                $orderedAt->greaterThan($now->copy()->subHours(4)) => $freshConfirmation,
                $daysAgo <= 3 => $recentConfirmation,
                default => $oldConfirmation,
            });

            // A customer moves house now and then: most orders reuse their
            // address, some give a new one in the same city.
            $address = MoroccanData::chance(85) ? $customer->address : MoroccanData::address($customer->city);

            $order = new Order;
            $order->reference = $codes->reference();
            $order->business_id = $business->id;
            $order->store_id = $store->id;
            $order->external_order_id = $fromStore ? (string) (1000 + $i) : null;
            $order->source_platform = $fromStore ? $store->platform->slug : $this->weightedRandom($channels);
            $order->assigned_agent_id = $confirmationStatus === OrderConfirmationStatus::NEW->value && $fromStore ? null : $agent->id;
            $order->customer_name = $customer->name;
            $order->customer_phone = $customer->phone;
            $order->customer_phone_hash = $customer->phone_hash;
            $order->customer_address = $address;
            $order->customer_city = $customer->city;
            $order->customer_ip_address = $fromStore ? MoroccanData::ip() : null;
            $order->notes = MoroccanData::chance(15) ? MoroccanData::orderNote() : null;
            $order->confirmation_status = OrderConfirmationStatus::from($confirmationStatus);
            $order->is_test = $isTest;
            $order->is_blacklist_flagged = $isBlacklisted;
            $order->ordered_at = $orderedAt;
            $order->created_at = $orderedAt;
            $order->updated_at = $orderedAt;

            if ($confirmationStatus === OrderConfirmationStatus::CANCELLED->value) {
                $order->cancellation_reason_code = MoroccanData::pick(OrderCancelReason::cases());
            }

            if ($confirmationStatus === OrderConfirmationStatus::CALLBACK->value) {
                $order->callback_at = $now->copy()->addHours(rand(1, 20))->startOfHour();
            }

            $outcomeAt = null;

            if ($confirmationStatus === OrderConfirmationStatus::SUBMITTED_TO_COURIER->value) {
                $guy = $this->deliveryGuys[$customer->city] ?? null;
                $ownDelivery = $guy !== null && MoroccanData::chance(60);

                $order->shipped_at = $this->notAfterNow($this->workingHour($orderedAt->copy()->addHours(rand(2, 30)), $orderedAt));
                $order->ready_for_pickup_at = null;

                $deliveryStatus = $ownDelivery
                    ? $this->ownDeliveryStatus($daysAgo)
                    : $this->courierDeliveryStatus($daysAgo);

                $order->delivery_status = OrderDeliveryStatus::from($deliveryStatus);
                $order->is_delivery_active = ! in_array($order->delivery_status, [OrderDeliveryStatus::DELIVERED, OrderDeliveryStatus::CANCELLED_AT_COURIER, OrderDeliveryStatus::RETURN_RECEIVED], true);

                if (in_array($order->delivery_status, [OrderDeliveryStatus::DELIVERED, OrderDeliveryStatus::REFUSED, OrderDeliveryStatus::RETURNED_IN_TRANSIT, OrderDeliveryStatus::RETURN_RECEIVED], true)) {
                    // Our guys settle a parcel the same or next day; a
                    // courier takes one to four.
                    $outcomeAt = $this->notAfterNow($this->workingHour($ownDelivery
                        ? $order->shipped_at->copy()->addHours(rand(3, 30))
                        : $order->shipped_at->copy()->addDays(rand(1, 4)), $order->shipped_at));
                }

                if (in_array($order->delivery_status, [OrderDeliveryStatus::RETURNED_IN_TRANSIT, OrderDeliveryStatus::RETURN_RECEIVED, OrderDeliveryStatus::REFUSED], true)) {
                    $order->return_reason_code = MoroccanData::pick(OrderReturnReason::cases());
                }

                if ($order->delivery_status === OrderDeliveryStatus::RETURN_RECEIVED) {
                    $order->return_received_at = $this->notAfterNow($outcomeAt->copy()->addDays(rand(1, 3)));
                }

                if ($ownDelivery) {
                    $order->deliveryGuy()->associate($guy);
                    $order->courier_tracking_number = $codes->localTracking($guy->delivery_city);
                    $order->courier_slug = 'own';
                    // His pay is the parcel's delivery cost, once delivered.
                    $order->delivery_cost = $order->delivery_status === OrderDeliveryStatus::DELIVERED ? $this->deliveryGuyRates[$guy->id] : 0;
                    $order->returned_cost = 0;
                    $order->refused_cost = 0;
                } else {
                    $deliveryAccount = MoroccanData::pick($this->deliveryAccounts);
                    $order->delivery_account_id = $deliveryAccount->id;
                    $order->courier_tracking_number = DemoCourierService::trackingNumber();
                    $order->courier_slug = $deliveryAccount->courier->slug;
                    $order->delivery_cost = $customer->city === 'Casablanca' ? 20 : MoroccanData::pick([30, 35, 35, 40]);

                    if ($order->delivery_status === OrderDeliveryStatus::OUT_FOR_DELIVERY) {
                        $order->delivery_driver_name = MoroccanData::name(false);
                        $order->delivery_driver_phone = MoroccanData::phone();
                    }

                    if (in_array($order->delivery_status, [OrderDeliveryStatus::RETURNED_IN_TRANSIT, OrderDeliveryStatus::RETURN_RECEIVED], true)) {
                        $order->returned_cost = $order->delivery_cost;
                    }

                    if ($order->delivery_status === OrderDeliveryStatus::REFUSED) {
                        $order->refused_cost = $order->delivery_cost;
                    }
                }

                $order->updated_at = $order->return_received_at ?? $outcomeAt ?? $order->shipped_at;

                if (! in_array($order->delivery_status, [OrderDeliveryStatus::AWAITING_PICKUP, OrderDeliveryStatus::CANCELLED_AT_COURIER], true)) {
                    $order->ready_for_pickup_at = $this->notAfterNow($order->shipped_at->copy()->addMinutes(rand(20, 150)));
                }
            }

            $order->total_amount = 1; // placeholder, recalculated after items below
            $order->save();

            $this->seedOrderItems($business, $order, $store);
            $this->buildStatusTrail($order, $agent, $outcomeAt);
            $this->seedCourierTracking($order);
        }
    }

    /** Mostly new faces, some regulars, the odd blacklisted number. */
    private function pickCustomer(): Customer
    {
        return match (true) {
            MoroccanData::chance(3) && $this->blacklistedCustomers !== [] => MoroccanData::pick($this->blacklistedCustomers),
            MoroccanData::chance(15) => MoroccanData::pick($this->loyalCustomers),
            default => MoroccanData::pick($this->customers),
        };
    }

    /** Where a courier parcel stands, by how old its order is. */
    private function courierDeliveryStatus(int $daysAgo): string
    {
        return $this->weightedRandom(match (true) {
            $daysAgo < 2 => [
                OrderDeliveryStatus::AWAITING_PICKUP->value => 40,
                OrderDeliveryStatus::READY_FOR_PICKUP->value => 30,
                OrderDeliveryStatus::IN_TRANSIT->value => 30,
            ],
            $daysAgo <= 10 => [
                OrderDeliveryStatus::DELIVERED->value => 45,
                OrderDeliveryStatus::IN_TRANSIT->value => 14,
                OrderDeliveryStatus::OUT_FOR_DELIVERY->value => 10,
                OrderDeliveryStatus::POSTPONED->value => 5,
                OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED->value => 4,
                OrderDeliveryStatus::REFUSED->value => 8,
                OrderDeliveryStatus::RETURNED_IN_TRANSIT->value => 6,
                OrderDeliveryStatus::RETURN_RECEIVED->value => 4,
                OrderDeliveryStatus::READY_FOR_PICKUP->value => 3,
                OrderDeliveryStatus::CANCELLED_AT_COURIER->value => 1,
            ],
            default => [
                OrderDeliveryStatus::DELIVERED->value => 74,
                OrderDeliveryStatus::REFUSED->value => 6,
                OrderDeliveryStatus::RETURNED_IN_TRANSIT->value => 3,
                OrderDeliveryStatus::RETURN_RECEIVED->value => 15,
                OrderDeliveryStatus::CANCELLED_AT_COURIER->value => 2,
            ],
        });
    }

    /** Where one of our own delivery guy's parcels stands. */
    private function ownDeliveryStatus(int $daysAgo): string
    {
        return $this->weightedRandom(match (true) {
            $daysAgo < 2 => [
                OrderDeliveryStatus::AWAITING_PICKUP->value => 35,
                OrderDeliveryStatus::READY_FOR_PICKUP->value => 30,
                OrderDeliveryStatus::OUT_FOR_DELIVERY->value => 35,
            ],
            $daysAgo <= 10 => [
                OrderDeliveryStatus::DELIVERED->value => 60,
                OrderDeliveryStatus::OUT_FOR_DELIVERY->value => 8,
                OrderDeliveryStatus::POSTPONED->value => 6,
                OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED->value => 6,
                OrderDeliveryStatus::REFUSED->value => 12,
                OrderDeliveryStatus::RETURN_RECEIVED->value => 8,
            ],
            default => [
                OrderDeliveryStatus::DELIVERED->value => 82,
                OrderDeliveryStatus::REFUSED->value => 4,
                OrderDeliveryStatus::RETURN_RECEIVED->value => 14,
            ],
        });
    }

    /** Mostly one item, sometimes two, rarely three — as COD orders go. */
    private function seedOrderItems(Business $business, Order $order, Store $store): void
    {
        $eligibleProducts = array_values(array_filter(
            $this->products,
            fn (Product $p): bool => $order->is_test ? $p->is_test : $p->store_id === $store->id && ! $p->is_test,
        ));

        $itemCount = (int) $this->weightedRandom([1 => 78, 2 => 18, 3 => 4]);
        $chosenProducts = collect($eligibleProducts)->random(min($itemCount, count($eligibleProducts)))->all();
        $total = 0;
        $lineItems = [];

        foreach ($chosenProducts as $product) {
            $variants = $this->variantsByProduct[$product->id] ?? [];
            $picked = $variants !== [] ? MoroccanData::pick($variants) : null;
            $variant = $picked['variant'] ?? null;
            $qty = (int) $this->weightedRandom([1 => 82, 2 => 15, 3 => 3]);
            $unitPrice = (float) ($variant->price ?? $product->price);

            $lineItems[] = [
                'business_id' => $business->id,
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'product_name_snapshot' => $picked ? "{$product->name} ({$picked['value']})" : $product->name,
                'sku_snapshot' => $variant->sku ?? $product->sku,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'created_at' => $order->ordered_at,
                'updated_at' => $order->ordered_at,
            ];

            $total += $qty * $unitPrice;

            if ($variant && $order->delivery_status === OrderDeliveryStatus::DELIVERED) {
                $variant->stockMovements()->create([
                    'business_id' => $business->id,
                    'type' => 'sale',
                    'quantity_change' => -$qty,
                    'note' => 'Commande '.$order->reference,
                    'created_at' => $order->shipped_at ?? $order->ordered_at,
                ]);
            }
        }

        OrderItem::insert($lineItems);
        $order->total_amount = round($total, 2);
        // updated_at is when the parcel's story ended, not now.
        Order::withoutTimestamps(fn () => $order->save());
    }

    /**
     * Everything that happened to an order, in order: the calls, the
     * confirmation, then each step of the delivery, as the live pipeline
     * logs them. The reports are rebuilt from it.
     */
    private function buildStatusTrail(Order $order, User $agent, ?CarbonInterface $outcomeAt): void
    {
        // [status, minutes after the one before]
        $steps = [];

        if ($order->confirmation_status !== OrderConfirmationStatus::NEW) {
            $steps[] = [OrderConfirmationStatus::ASSIGNED, rand(3, 40)];

            // Some clients don't pick up on the first try.
            for ($attempt = $order->confirmation_status === OrderConfirmationStatus::ASSIGNED ? 0 : rand(0, 2); $attempt > 0; $attempt--) {
                $steps[] = [OrderConfirmationStatus::NO_ANSWER, rand(20, 180)];
            }

            // An order that reached the courier passed through CONFIRMED
            // first (UC-7 → UC-12).
            if ($order->confirmation_status === OrderConfirmationStatus::SUBMITTED_TO_COURIER) {
                $steps[] = [OrderConfirmationStatus::CONFIRMED, rand(5, 120)];
            } elseif ($order->confirmation_status !== OrderConfirmationStatus::ASSIGNED) {
                $steps[] = [$order->confirmation_status, rand(5, 120)];
            }
        }

        // Squeezed when needed, so nothing is dated after the parcel left
        // or after now.
        $room = max(1.0, $order->ordered_at->diffInMinutes($order->shipped_at ?? now()) * 0.9);
        $squeeze = min(1.0, $room / max(1, array_sum(array_column($steps, 1))));

        $events = [$this->event($order, null, OrderConfirmationStatus::NEW->value, null, $order->ordered_at)];
        $previous = OrderConfirmationStatus::NEW->value;
        $cursor = $order->ordered_at->copy();

        foreach ($steps as [$status, $minutes]) {
            $cursor = $cursor->copy()->addSeconds((int) ($minutes * 60 * $squeeze));
            $events[] = $this->event($order, $previous, $status->value, $agent->id, $cursor, $status === OrderConfirmationStatus::CANCELLED
                ? $order->cancellation_reason_code?->description()
                : null);
            $previous = $status->value;
        }

        if ($order->delivery_status !== null) {
            $events[] = $this->event($order, $previous, OrderConfirmationStatus::SUBMITTED_TO_COURIER->value, $agent->id, $order->shipped_at);
            $previous = OrderConfirmationStatus::SUBMITTED_TO_COURIER->value;

            $last = $order->shipped_at;

            foreach ($this->deliverySteps($order, $outcomeAt) as [$status, $at]) {
                // Today's parcels are squeezed against now: keep the order.
                $last = $at->lessThan($last) ? $last : $at;
                $events[] = $this->event($order, $previous, $status->value, match (true) {
                    $status === OrderDeliveryStatus::AWAITING_PICKUP => $agent->id,
                    in_array($status, [OrderDeliveryStatus::READY_FOR_PICKUP, OrderDeliveryStatus::RETURN_RECEIVED], true) => $this->fulfilmentAgents[0]->id,
                    default => $order->delivery_guy_id,
                }, $last);
                $previous = $status->value;
            }
        }

        OrderStatusEvent::insert($events);
    }

    /** @return array<string, mixed> */
    private function event(Order $order, ?string $from, string $to, ?int $userId, CarbonInterface $at, ?string $note = null): array
    {
        return [
            'business_id' => $order->business_id,
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by_user_id' => $userId,
            'note' => $note,
            'created_at' => $at,
        ];
    }

    /**
     * The parcel's steps up to where it stands now, each with its time.
     *
     * @return list<array{0: OrderDeliveryStatus, 1: CarbonInterface}>
     */
    private function deliverySteps(Order $order, ?CarbonInterface $outcomeAt): array
    {
        $final = $order->delivery_status;
        $own = $order->delivery_guy_id !== null;
        $steps = [[OrderDeliveryStatus::AWAITING_PICKUP, $order->shipped_at]];

        if ($final === OrderDeliveryStatus::AWAITING_PICKUP) {
            return $steps;
        }

        if ($final === OrderDeliveryStatus::CANCELLED_AT_COURIER) {
            return [...$steps, [$final, $this->notAfterNow($order->shipped_at->copy()->addHours(rand(2, 20)))]];
        }

        $steps[] = [OrderDeliveryStatus::READY_FOR_PICKUP, $order->ready_for_pickup_at];

        if ($final === OrderDeliveryStatus::READY_FOR_PICKUP) {
            return $steps;
        }

        // What is left to walk through, between leaving the warehouse and
        // the outcome (or a point in time already behind us).
        $middle = $own ? [] : [OrderDeliveryStatus::IN_TRANSIT];

        if ($final !== OrderDeliveryStatus::IN_TRANSIT) {
            $middle[] = OrderDeliveryStatus::OUT_FOR_DELIVERY;
        }

        if ($final === OrderDeliveryStatus::RETURNED_IN_TRANSIT) {
            $middle[] = OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED;
        } elseif ($final === OrderDeliveryStatus::RETURN_RECEIVED) {
            $middle[] = $own ? OrderDeliveryStatus::REFUSED : OrderDeliveryStatus::RETURNED_IN_TRANSIT;
        }

        if (! in_array($final, [...$middle, OrderDeliveryStatus::RETURN_RECEIVED], true)) {
            $middle[] = $final;
        }

        $from = $order->ready_for_pickup_at;
        $end = $outcomeAt ?? $this->notAfterNow($from->copy()->addHours(rand(5, 40)));
        $gap = max(0, $from->diffInSeconds($end)) / count($middle);

        foreach ($middle as $n => $status) {
            $steps[] = [$status, $n === count($middle) - 1 ? $end : $from->copy()->addSeconds((int) ($gap * ($n + 1)))];
        }

        if ($final === OrderDeliveryStatus::RETURN_RECEIVED) {
            $steps[] = [$final, $order->return_received_at];
        }

        return $steps;
    }

    /** The same journey in the courier's own words, for the order's tracking tab. */
    private function seedCourierTracking(Order $order): void
    {
        if ($order->delivery_account_id === null) {
            return;
        }

        $labels = [
            OrderDeliveryStatus::AWAITING_PICKUP->value => 'Attente de ramassage',
            OrderDeliveryStatus::IN_TRANSIT->value => 'Expédié',
            OrderDeliveryStatus::OUT_FOR_DELIVERY->value => 'Mise en distribution',
            OrderDeliveryStatus::POSTPONED->value => 'Reporté',
            OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED->value => 'Pas de réponse + SMS',
            OrderDeliveryStatus::REFUSED->value => 'Refusé',
            OrderDeliveryStatus::DELIVERED->value => 'Livré',
            OrderDeliveryStatus::RETURNED_IN_TRANSIT->value => 'Retourné',
            OrderDeliveryStatus::CANCELLED_AT_COURIER->value => 'Annulé',
        ];

        $rows = OrderStatusEvent::where('order_id', $order->id)->whereIn('to_status', array_keys($labels))->orderBy('id')->get()
            ->map(fn (OrderStatusEvent $event): array => [
                'business_id' => $order->business_id,
                'order_id' => $order->id,
                'status' => $labels[$event->to_status],
                'delivery_status' => $event->to_status,
                'payment_state' => $event->to_status !== OrderDeliveryStatus::DELIVERED->value ? null
                    : (Carbon::parse($event->created_at)->lt(now()->subDays(7)) ? 'Payé' : 'Non Payé'),
                'happened_at' => $event->created_at,
                'created_at' => $event->created_at,
            ])->all();

        CourierTrackingEvent::insertOrIgnore($rows);
    }

    /** What each customer really did, read back from the seeded orders. */
    private function refreshCustomerCounts(): void
    {
        foreach ([...$this->customers, ...$this->blacklistedCustomers] as $customer) {
            $orders = Order::where('business_id', $customer->business_id)
                ->where('customer_phone_hash', $customer->phone_hash)
                ->get(['delivery_status', 'ordered_at']);

            $delivered = $orders->where('delivery_status', OrderDeliveryStatus::DELIVERED)->count();

            $customer->update([
                'orders_count' => $orders->count(),
                'delivered_orders_count' => $delivered,
                'returned_orders_count' => $orders->filter(fn (Order $o) => in_array($o->delivery_status, [
                    OrderDeliveryStatus::REFUSED,
                    OrderDeliveryStatus::RETURNED_IN_TRANSIT,
                    OrderDeliveryStatus::RETURN_RECEIVED,
                ], true))->count(),
                'last_order_at' => $orders->max('ordered_at'),
                'is_best_customer' => $delivered >= 3,
            ]);
        }
    }

    private function seedCommissions(Business $business): void
    {
        foreach ($this->agents as $agent) {
            CommissionRule::create([
                'trigger_status' => OrderConfirmationStatus::CONFIRMED->value,
                'amount_type' => CommissionAmountType::FIXED,
                'is_active' => true,
                'business_id' => $business->id,
                'user_id' => $agent->id,
                'payment_mode' => CommissionPaymentMode::COMMISSION,
                'amount' => MoroccanData::pick([8, 10, 12, 15]),
            ]);
        }

        foreach ($this->fulfilmentAgents as $fulfilmentAgent) {
            CommissionRule::create([
                'payment_mode' => CommissionPaymentMode::SALARY,
                'salary_period' => SalaryPeriod::MONTHLY,
                'is_active' => true,
                'business_id' => $business->id,
                'user_id' => $fulfilmentAgent->id,
                'salary_amount' => MoroccanData::pick([3000, 3500, 4000]),
            ]);
        }

        foreach ($this->agents as $agent) {
            $rule = CommissionRule::where('business_id', $business->id)->where('user_id', $agent->id)->first();

            $orders = Order::where('business_id', $business->id)
                ->where('assigned_agent_id', $agent->id)
                ->where('is_test', false)
                ->whereIn('confirmation_status', [OrderConfirmationStatus::CONFIRMED, OrderConfirmationStatus::SUBMITTED_TO_COURIER])
                ->get();

            if ($orders->isEmpty()) {
                continue;
            }

            // One paid invoice covering an older period, one draft covering the current period.
            $pastPeriodStart = Carbon::now()->subMonths(2)->startOfMonth();
            $pastPeriodEnd = $pastPeriodStart->copy()->endOfMonth();
            $currentPeriodStart = Carbon::now()->startOfMonth();
            $currentPeriodEnd = Carbon::now()->endOfMonth();

            $pastOrders = $orders->filter(fn (Order $o) => $o->ordered_at->between($pastPeriodStart, $pastPeriodEnd));
            $currentOrders = $orders->filter(fn (Order $o) => $o->ordered_at->between($currentPeriodStart, $currentPeriodEnd));

            $invoice = null;
            if ($pastOrders->isNotEmpty()) {
                $invoice = Invoice::create([
                    'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
                    'status' => 'paid',
                    'total_amount' => 0,
                    'business_id' => $business->id,
                    'user_id' => $agent->id,
                    'period_start' => $pastPeriodStart->toDateString(),
                    'period_end' => $pastPeriodEnd->toDateString(),
                ]);
            }

            $ledgerRows = [];
            $invoiceTotal = 0;
            $amount = (float) $rule->amount;

            foreach ($orders as $order) {
                $isPastPeriod = $pastOrders->contains('id', $order->id);

                $ledgerRows[] = [
                    'business_id' => $business->id,
                    'user_id' => $agent->id,
                    'order_id' => $order->id,
                    'commission_rule_id' => $rule->id,
                    'invoice_id' => $isPastPeriod ? $invoice?->id : null,
                    'amount' => $amount,
                    'entry_type' => 'earned',
                    'reversed_entry_id' => null,
                    'created_at' => $order->ordered_at,
                ];

                if ($isPastPeriod) {
                    $invoiceTotal += $amount;
                }
            }

            CommissionLedgerEntry::insert($ledgerRows);

            if ($invoice && $invoiceTotal > 0) {
                $invoice->total_amount = round($invoiceTotal, 2);
                $invoice->save();
            }

            if ($currentOrders->isNotEmpty()) {
                Invoice::create([
                    'invoice_number' => 'INV-'.strtoupper(Str::random(8)),
                    'business_id' => $business->id,
                    'user_id' => $agent->id,
                    'period_start' => $currentPeriodStart->toDateString(),
                    'period_end' => $currentPeriodEnd->toDateString(),
                    'total_amount' => round($currentOrders->count() * $amount, 2),
                    'status' => 'draft',
                ]);
            }
        }
    }

    /**
     * Each delivery guy's pay per delivered parcel, and his weekly cash
     * hand-overs: every week before last is settled, the same way the
     * settlements page does it, one of them short so a balance carries.
     */
    private function seedDeliveryGuyPay(Business $business): void
    {
        $admin = User::where('business_id', $business->id)->where('role', UserRole::ADMIN)->first();

        foreach ($this->deliveryGuys as $guy) {
            $rate = $this->deliveryGuyRates[$guy->id];

            $rule = CommissionRule::create([
                'trigger_status' => 'delivered',
                'amount_type' => CommissionAmountType::FIXED,
                'is_active' => true,
                'business_id' => $business->id,
                'user_id' => $guy->id,
                'payment_mode' => CommissionPaymentMode::COMMISSION,
                'amount' => $rate,
            ]);

            $delivered = Order::where('business_id', $business->id)
                ->where('delivery_guy_id', $guy->id)
                ->where('delivery_status', OrderDeliveryStatus::DELIVERED)
                ->get();

            // Delivered on: the day its trail says so.
            $deliveredAt = OrderStatusEvent::whereIn('order_id', $delivered->pluck('id'))
                ->where('to_status', OrderDeliveryStatus::DELIVERED->value)
                ->pluck('created_at', 'order_id');
            $delivered = $delivered->sortBy(fn (Order $order) => $deliveredAt[$order->id]);

            CommissionLedgerEntry::insert($delivered->where('is_test', false)->map(fn (Order $order) => [
                'business_id' => $business->id,
                'user_id' => $guy->id,
                'order_id' => $order->id,
                'commission_rule_id' => $rule->id,
                'invoice_id' => null,
                'amount' => $rate,
                'entry_type' => 'earned',
                'reversed_entry_id' => null,
                'description' => 'Parcel delivered',
                'created_at' => $deliveredAt[$order->id],
            ])->values()->all());

            $lastWeek = Carbon::now()->subWeek()->startOfWeek();
            $weeks = $delivered
                ->filter(fn (Order $order) => Carbon::parse($deliveredAt[$order->id])->lessThan($lastWeek))
                ->groupBy(fn (Order $order) => Carbon::parse($deliveredAt[$order->id])->startOfWeek()->toDateString());

            $carried = 0.0;
            $shortWeek = $weeks->isEmpty() ? null : $weeks->keys()->random();

            foreach ($weeks as $week => $parcels) {
                $expected = round($parcels->sum(fn (Order $o) => (float) $o->total_amount - (float) $o->delivery_cost) + $carried, 2);
                $received = $week === $shortWeek ? round($expected - MoroccanData::pick([50, 100, 150]), 2) : $expected;
                $difference = round($received - $expected, 2);

                $settlement = DeliveryCashSettlement::create([
                    'business_id' => $business->id,
                    'user_id' => $guy->id,
                    'settled_by_user_id' => $admin?->id,
                    'amount' => $expected,
                    'received_amount' => $received,
                    'difference_amount' => $difference,
                    'balance_after' => abs($difference) < 0.01 ? 0 : round(-$difference, 2),
                    'parcels_count' => $parcels->count(),
                    'status' => abs($difference) < 1 ? 'reconciled' : 'disputed',
                    'note' => $difference < 0 ? 'Il manque une partie, à rendre la semaine prochaine.' : null,
                ]);

                $settlement->forceFill(['created_at' => Carbon::parse($week)->endOfWeek()->setTime(18, 0)])->save();

                Order::withoutTimestamps(fn () => Order::whereIn('id', $parcels->pluck('id'))->update(['delivery_cash_settlement_id' => $settlement->id]));

                $carried = (float) $settlement->balance_after;
            }
        }
    }

    /**
     * What each courier owed for its delivered parcels, month by month: two
     * months ago settled to the dirham, last month paid short and disputed
     * on the first account, this month still open.
     */
    private function seedCourierSettlements(Business $business): void
    {
        foreach ($this->deliveryAccounts as $i => $account) {
            foreach ([2, 1, 0] as $monthsAgo) {
                $start = Carbon::now()->startOfMonth()->subMonths($monthsAgo);
                $end = $start->copy()->endOfMonth();

                $expected = round((float) Order::where('delivery_account_id', $account->id)
                    ->where('delivery_status', OrderDeliveryStatus::DELIVERED)
                    ->where('is_test', false)
                    ->whereBetween('updated_at', [$start, $end])
                    ->sum(DB::raw('total_amount - delivery_cost')), 2);

                if ($expected <= 0) {
                    continue;
                }

                $short = $monthsAgo === 1 && $i === 0 ? (float) MoroccanData::pick([149, 249, 319]) : 0.0;
                $paid = $monthsAgo > 0;

                CourierSettlement::create([
                    'business_id' => $business->id,
                    'delivery_account_id' => $account->id,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'expected_amount' => $expected,
                    'actual_amount' => $paid ? $expected - $short : null,
                    'difference_amount' => $paid ? -$short : null,
                    'status' => match (true) {
                        ! $paid => 'pending',
                        $short > 0 => 'disputed',
                        default => 'reconciled',
                    },
                    'reconciled_at' => $paid && $short === 0.0 ? $end->copy()->addDays(3) : null,
                    'reconciled_by' => $paid && $short === 0.0 ? $this->admin->id : null,
                    'notes' => $short > 0 ? 'Écart en cours de vérification avec le transporteur.' : null,
                ]);
            }
        }
    }

    /** A few words between the admin and the team, today. */
    private function seedTeamMessages(Business $business): void
    {
        $threads = [
            [$this->agents[0], [
                [false, 'Bonjour, il reste 12 commandes à appeler, je termine avant midi.'],
                [true, 'Super, merci. Commence par les commandes de Casablanca.'],
                [false, 'D\'accord 👍'],
                [false, 'Une cliente demande une livraison samedi, c\'est possible ?'],
            ]],
            [$this->fulfilmentAgents[0], [
                [true, 'Les colis de ce matin sont prêts ?'],
                [false, 'Oui, tous scannés. Le transporteur passe à 16h.'],
                [true, 'Parfait.'],
            ]],
            [$this->agents[1], [
                [false, 'J\'ai confirmé 18 commandes hier, le meilleur jour du mois !'],
                [true, 'Bravo ! Continue comme ça 👏'],
            ]],
        ];

        foreach ($threads as $t => [$colleague, $lines]) {
            [$low, $high] = $this->admin->id < $colleague->id ? [$this->admin, $colleague] : [$colleague, $this->admin];
            $conversation = Conversation::create(['business_id' => $business->id, 'user_low_id' => $low->id, 'user_high_id' => $high->id]);
            $at = now()->subMinutes(35 + $t * 95);
            $lastRead = 0;
            $message = null;

            foreach ($lines as $n => [$fromAdmin, $body]) {
                $message = (new Message)->forceFill([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $fromAdmin ? $this->admin->id : $colleague->id,
                    'body' => $body,
                    'created_at' => $at->copy()->addMinutes($n * 4),
                    'updated_at' => $at->copy()->addMinutes($n * 4),
                ]);
                $message->save();
                $lastRead = $fromAdmin || $t > 0 ? $message->id : $lastRead;
            }

            // The first thread ends with something the admin has not read.
            $conversation->update([
                'last_message_at' => $message->created_at,
                $conversation->readColumn($this->admin) => $lastRead,
                $conversation->readColumn($colleague) => $message->id,
            ]);
        }
    }

    private function seedPerformanceTargets(Business $business): void
    {
        foreach ($this->agents as $agent) {
            PerformanceTarget::create([
                'metric' => PerformanceMetric::CONFIRMATION_RATE->value,
                'target_percentage' => rand(70, 85),
                'period' => PerformanceTargetPeriod::MONTHLY->value,
                'min_orders_for_evaluation' => 10,
                'is_active' => true,
                'business_id' => $business->id,
                'user_id' => $agent->id,
            ]);
        }
    }

    /**
     * The seeder builds full status trails (buildStatusTrail) and real
     * ledger entries, so instead of hand-synthesizing summary rows — a
     * second implementation of the stats math that would drift from the
     * live listeners — it runs the same stats:rebuild replay production
     * uses as its nightly correctness safety net. One math, one truth:
     * counts, rates, revenue, commission, duration sums, the courier and
     * product dimensions, and the hourly best-hour buckets all land
     * exactly as the real pipeline would have written them.
     */
    private function seedDailyStatsSummary(Business $business): void
    {
        Artisan::call('stats:rebuild', ['--business' => $business->id]);
    }

    private function seedDailyStatsReasons(Business $business): void
    {
        DailyStatsReason::where('business_id', $business->id)->delete();

        $cancelled = Order::where('business_id', $business->id)
            ->where('confirmation_status', OrderConfirmationStatus::CANCELLED)
            ->whereNotNull('cancellation_reason_code')
            ->get()
            ->groupBy(fn (Order $o) => $o->ordered_at->toDateString().'|'.$o->cancellation_reason_code->value);

        foreach ($cancelled as $key => $orders) {
            [$date, $reasonCode] = explode('|', $key);
            $this->makeDailyStatsReasonRow($business->id, $date, 'cancel', $reasonCode, $orders->count());
        }

        $returned = Order::where('business_id', $business->id)
            ->whereIn('delivery_status', [OrderDeliveryStatus::RETURNED_IN_TRANSIT, OrderDeliveryStatus::RETURN_RECEIVED])
            ->whereNotNull('return_reason_code')
            ->get()
            ->groupBy(fn (Order $o) => ($o->return_received_at ?? $o->shipped_at ?? $o->ordered_at)->toDateString().'|'.$o->return_reason_code->value);

        foreach ($returned as $key => $orders) {
            [$date, $reasonCode] = explode('|', $key);
            $this->makeDailyStatsReasonRow($business->id, $date, 'return', $reasonCode, $orders->count());
        }
    }

    private function makeDailyStatsReasonRow(int $businessId, string $date, string $reasonType, string $reasonCode, int $count): void
    {
        DailyStatsReason::create([
            'business_id' => $businessId,
            'store_id' => null,
            'agent_id' => null,
            'stat_date' => $date,
            'reason_type' => $reasonType,
            'reason_code' => $reasonCode,
            'count' => $count,
        ]);
    }

    /** The same day between 9:00 and 20:00, but never before $after. */
    private function workingHour(CarbonInterface $at, CarbonInterface $after): Carbon
    {
        $at = Carbon::instance($at)->setTime(rand(9, 19), rand(0, 59), rand(0, 59));

        return $at->lessThanOrEqualTo($after->copy()->addMinutes(30)) ? $at->addDay() : $at;
    }

    /** A timestamp the seeder computed, never later than now. */
    private function notAfterNow(CarbonInterface $at): Carbon
    {
        return $at->greaterThan(Carbon::now()) ? Carbon::now()->subMinutes(rand(1, 30)) : Carbon::instance($at);
    }

    /** @param array<int|string, int> $weights */
    private function weightedRandom(array $weights): string
    {
        $total = array_sum($weights);
        $rand = mt_rand(1, (int) $total);
        $cumulative = 0;

        foreach ($weights as $value => $weight) {
            $cumulative += $weight;
            if ($rand <= $cumulative) {
                return (string) $value;
            }
        }

        return (string) array_key_first($weights);
    }
}
