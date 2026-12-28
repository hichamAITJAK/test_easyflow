<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\AccountStatusController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Commissions\CommissionEntryController;
use App\Http\Controllers\Customers\CustomerController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Delivery\DeliveryController;
use App\Http\Controllers\DeliveryCouriers\DeliveryAccountController;
use App\Http\Controllers\DeliveryCouriers\DeliveryCourrierConnectionController;
use App\Http\Controllers\Finance\CashTrackingController;
use App\Http\Controllers\Fulfillment\FulfillmentWebController;
use App\Http\Controllers\Fulfillment\LocalDeliveryController;
use App\Http\Controllers\Inbox\InboxController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Manager\DashboardController as ManagerDashboardController;
use App\Http\Controllers\Manager\PortfolioController as ManagerPortfolioController;
use App\Http\Controllers\Messages\MessageController;
use App\Http\Controllers\Orders\OrderController;
use App\Http\Controllers\Orders\ParcelController;
use App\Http\Controllers\Products\ProductController;
use App\Http\Controllers\Products\ProductInventoryController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Settlements\CourierSettlementController;
use App\Http\Controllers\Stores\LightfunnelsConnectionController;
use App\Http\Controllers\Stores\ShopifyConnectionController;
use App\Http\Controllers\Stores\StoreConnectionController;
use App\Http\Controllers\Stores\StoreController;
use App\Http\Controllers\Stores\StoreepConnectionController;
use App\Http\Controllers\Stores\WooCommerceConnectionController;
use App\Http\Controllers\Stores\YouCanConnectionController;
use App\Http\Controllers\SuperAdmin\AccountManagerController as SuperAdminAccountManagerController;
use App\Http\Controllers\SuperAdmin\BusinessController as SuperAdminBusinessController;
use App\Http\Controllers\SuperAdmin\CourierController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\PlatformController;
use App\Http\Controllers\SuperAdmin\QueueController;
use App\Http\Controllers\Tools\ProfitCalculatorController;
use App\Http\Controllers\Users\DeliveryCashSettlementController;
use App\Http\Controllers\Users\UserController;
use App\Http\Controllers\WhatsApp\WhatsAppAccountController;
use App\Http\Controllers\WhatsApp\WhatsAppAlertController;
use App\Http\Controllers\WhatsApp\WhatsAppAutomationController;
use App\Http\Controllers\WhatsApp\WhatsAppCampaignController;
use App\Http\Controllers\WhatsApp\WhatsAppController;
use App\Http\Controllers\WhatsApp\WhatsAppTemplateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => redirect()->route('dashboard'))->name('home');

// Guests may switch language too (cookie only); signed-in users also save it on their account.
Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');

Route::get('account-status', [AccountStatusController::class, 'show'])->name('account-status');

Route::middleware('guest')->group(function () {
    Route::get('auth/google/redirect', [GoogleLoginController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('auth/google/callback', [GoogleLoginController::class, 'callback'])->name('auth.google.callback');
    Route::get('auth/google/complete', [GoogleLoginController::class, 'showComplete'])->name('auth.google.complete');
    Route::post('auth/google/complete', [GoogleLoginController::class, 'complete'])->name('auth.google.complete.store');
});

// Platform-level surface for onboarding and managing tenant businesses.
// Strictly separate from the tenant app: super_admin only, forbidden for
// every other role (owner/admin/agents), and never linked from tenant nav.
Route::prefix('super-admin')->name('super-admin.')->middleware(['auth', 'verified', 'can:manage-platform'])->group(function () {
    Route::get('/', function () {
        return to_route('super-admin.dashboard');
    })->name('home');

    Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->name('dashboard');
    // His conversations with account managers and business admins.
    Route::get('/messages', [MessageController::class, 'platform'])->name('messages');

    Route::prefix('businesses')->name('businesses.')->group(function () {
        Route::get('/', [SuperAdminBusinessController::class, 'index'])->name('index');
        Route::get('/create', [SuperAdminBusinessController::class, 'create'])->name('create');
        Route::post('/', [SuperAdminBusinessController::class, 'store'])->name('store');
        Route::get('/{business}', [SuperAdminBusinessController::class, 'show'])->name('show');
        Route::get('/{business}/edit', [SuperAdminBusinessController::class, 'edit'])->name('edit');
        Route::patch('/{business}', [SuperAdminBusinessController::class, 'update'])->name('update');
        Route::patch('/{business}/status', [SuperAdminBusinessController::class, 'updateStatus'])->name('status');
        Route::patch('/{business}/users/{user}/password', [SuperAdminBusinessController::class, 'resetUserPassword'])->name('users.password');
    });

    // Account managers: platform staff, each with his businesses and pay.
    Route::prefix('account-managers')->name('account-managers.')->group(function () {
        Route::get('/', [SuperAdminAccountManagerController::class, 'index'])->name('index');
        Route::get('/create', [SuperAdminAccountManagerController::class, 'create'])->name('create');
        Route::post('/', [SuperAdminAccountManagerController::class, 'store'])->name('store');
        Route::get('/{accountManager}/edit', [SuperAdminAccountManagerController::class, 'edit'])->name('edit');
        Route::patch('/{accountManager}', [SuperAdminAccountManagerController::class, 'update'])->name('update');
        Route::post('/{accountManager}/payout', [SuperAdminAccountManagerController::class, 'payOut'])->name('payout');
        Route::post('/{accountManager}/salary', [SuperAdminAccountManagerController::class, 'recordSalary'])->name('salary');
    });

    // E-commerce platforms and delivery couriers are edit-only: their slugs
    // key the EcomPlatform/Courier enums that resolve each integration's
    // service class, so rows are created in code, not from the panel.
    Route::prefix('platforms')->name('platforms.')->group(function () {
        Route::get('/', [PlatformController::class, 'index'])->name('index');
        Route::get('/{platform}/edit', [PlatformController::class, 'edit'])->name('edit');
        Route::patch('/{platform}', [PlatformController::class, 'update'])->name('update');
    });

    Route::prefix('couriers')->name('couriers.')->group(function () {
        Route::get('/', [CourierController::class, 'index'])->name('index');
        Route::get('/{courier}/edit', [CourierController::class, 'edit'])->name('edit');
        Route::patch('/{courier}', [CourierController::class, 'update'])->name('update');
        Route::get('/{courier}/cities', [CourierController::class, 'cities'])->name('cities');
        // Flat name, not `cities.sync`: Wayfinder maps a nested route name
        // onto a property of the parent `cities` helper, which collides.
        Route::post('/{courier}/cities/sync', [CourierController::class, 'syncCities'])->name('sync-cities');
    });

    // Queue health, read from the database queue tables. Not Horizon: the
    // PRD keeps the durable queue off Redis, which is all Horizon monitors.
    Route::prefix('queue')->name('queue.')->group(function () {
        Route::get('/', [QueueController::class, 'index'])->name('index');
        Route::post('/failed/retry-all', [QueueController::class, 'retryAll'])->name('retry-all');
        Route::delete('/failed', [QueueController::class, 'flush'])->name('flush');
        Route::post('/failed/{uuid}/retry', [QueueController::class, 'retry'])->name('retry');
        Route::delete('/failed/{uuid}', [QueueController::class, 'forget'])->name('forget');
    });
});

// An account manager's own space: the businesses the super admin gave him,
// the dashboard across them, their users' passwords, and what the platform
// owes him. Opening a business sends him into the tenant app as its admin.
Route::prefix('manager')->name('manager.')->middleware(['auth', 'verified', 'can:manage-portfolio'])->group(function () {
    Route::get('/', [ManagerPortfolioController::class, 'index'])->name('home');
    Route::get('/dashboard', [ManagerDashboardController::class, 'index'])->name('dashboard');
    Route::get('/commissions', [ManagerPortfolioController::class, 'commissions'])->name('commissions');
    // His conversations of every business, and with the super admin.
    Route::get('/messages', [MessageController::class, 'portfolio'])->name('messages');
    Route::post('/businesses/{business}/open', [ManagerPortfolioController::class, 'open'])->name('businesses.open');
    Route::get('/businesses/{business}', [ManagerPortfolioController::class, 'show'])->name('businesses.show');
    Route::post('/businesses/{business}/users/{user}/password', [ManagerPortfolioController::class, 'resetUserPassword'])->name('businesses.users.password');
});

// Messages, as JSON: the page asks for news every few seconds. Writes are
// POST only (see lib/method-spoofing.ts). Photos are served through the
// controller, never from a public folder. Shared by the three Messages
// pages (a business's, the account manager's, the super admin's), so the
// tenant gate is not asked here: TeamChat decides every call.
Route::prefix('messages')->name('messages.')->middleware(['auth', 'verified', 'can:use-messages'])->group(function () {
    Route::get('/feed', [MessageController::class, 'feed'])->name('feed');
    Route::get('/thread', [MessageController::class, 'thread'])->name('thread');
    Route::get('/unread', [MessageController::class, 'unread'])->name('unread');
    Route::get('/orders', [MessageController::class, 'orders'])->name('orders');
    Route::post('/to/{recipient}', [MessageController::class, 'send'])->middleware('throttle:60,1')->name('send');
    Route::post('/items/{message}/edit', [MessageController::class, 'edit'])->name('items.edit');
    Route::post('/items/{message}/delete', [MessageController::class, 'destroy'])->name('items.delete');
    Route::get('/items/{message}/image', [MessageController::class, 'image'])->name('items.image');
});

// The dashboard is the app's default landing spot — it is what "/", a stale
// bookmark, a shared link and Fortify's own fallback redirect all land on.
// So it sits outside the tenant gate and forwards by role instead of
// refusing: a 403 here reads as a broken account, while a redirect simply
// puts each role where they were going. Super admins have no business and
// belong in the platform panel; fulfilment agents belong in their scan
// workspace; everyone else gets the tenant dashboard itself.
Route::middleware(['auth', 'verified'])->get('dashboard', function (Request $request, DashboardController $controller) {
    return match ($request->user()->role) {
        UserRole::SUPER_ADMIN => redirect()->route('super-admin.home'),
        // With no business open there is no tenant dashboard to show.
        UserRole::ACCOUNT_MANAGER => $request->user()->business_id === null
            ? redirect()->route('manager.home')
            : $controller->index($request),
        UserRole::FULFILMENT_AGENT => redirect()->route('fulfillment.index'),
        UserRole::DELIVERY_GUY => redirect()->route('delivery.index'),
        default => $controller->index($request),
    };
})->name('dashboard');

Route::middleware(['auth', 'verified', 'can:access-tenant-app'])->group(function () {
    Route::resource('users', UserController::class)
        ->except(['show'])
        ->middleware('can:manage-users');
    // Own delivery: the admin records the COD cash a delivery guy handed over.
    Route::post('users/{user}/cash-settlements', [DeliveryCashSettlementController::class, 'store'])
        ->middleware('can:manage-users')
        ->name('users.cash-settlements.store');

    Route::middleware('can:manage-users')->group(function () {
        // WhatsApp Business API module (PRD 13): an integration like the
        // stores and couriers, so it sits beside them under Setup. One
        // page per concern behind a shared sub-navigation.
        Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
            Route::get('/', [WhatsAppController::class, 'numbers'])->name('index');
            Route::get('/link', [WhatsAppController::class, 'link'])->name('link');
            Route::get('/numbers/{account}', [WhatsAppController::class, 'show'])->name('numbers.show');
            Route::get('/templates', [WhatsAppController::class, 'templates'])->name('templates.index');
            Route::get('/automations', [WhatsAppController::class, 'automations'])->name('automations.index');
            Route::get('/automations/templates', [WhatsAppController::class, 'automationTemplates'])->name('automations.gallery');
            Route::get('/automations/new', [WhatsAppController::class, 'createAutomation'])->name('automations.create');
            Route::get('/automations/{automation}/edit', [WhatsAppController::class, 'editAutomation'])->name('automations.edit');
            Route::get('/campaigns', [WhatsAppCampaignController::class, 'index'])->name('campaigns.index');
            Route::get('/campaigns/new', [WhatsAppCampaignController::class, 'create'])->name('campaigns.create');
            Route::get('/campaigns/{campaign}', [WhatsAppCampaignController::class, 'show'])->name('campaigns.show');
            Route::get('/campaigns/{campaign}/edit', [WhatsAppCampaignController::class, 'edit'])->name('campaigns.edit');
            Route::get('/requests', [WhatsAppAlertController::class, 'index'])->name('requests.index');
            Route::post('/requests/{alert}/resolve', [WhatsAppAlertController::class, 'resolve'])->name('requests.resolve');
            Route::get('/usage', [WhatsAppController::class, 'usage'])->name('usage.index');
            Route::get('/usage/export', [WhatsAppController::class, 'exportUsage'])->name('usage.export');
            Route::put('/usage/budget', [WhatsAppController::class, 'updateBudget'])->name('usage.budget');

            Route::post('/accounts', [WhatsAppAccountController::class, 'store'])->name('accounts.store');
            Route::patch('/accounts/{account}', [WhatsAppAccountController::class, 'update'])->name('accounts.update');
            Route::post('/accounts/{account}/refresh', [WhatsAppAccountController::class, 'refresh'])->name('accounts.refresh');
            Route::post('/accounts/{account}/token', [WhatsAppAccountController::class, 'replaceToken'])->name('accounts.token');
            Route::post('/accounts/{account}/default', [WhatsAppAccountController::class, 'makeDefault'])->name('accounts.default');
            Route::put('/accounts/{account}/stores', [WhatsAppAccountController::class, 'assignStores'])->name('accounts.stores');
            Route::put('/stores/{store}/number', [WhatsAppAccountController::class, 'assignNumber'])->name('stores.number');
            Route::post('/accounts/{account}/test', [WhatsAppAccountController::class, 'test'])->middleware('throttle:10,1')->name('accounts.test');
            Route::put('/accounts/{account}/quiet-hours', [WhatsAppAccountController::class, 'quietHours'])->name('accounts.quiet-hours');
            Route::delete('/accounts/{account}', [WhatsAppAccountController::class, 'destroy'])->name('accounts.destroy');

            Route::post('/templates', [WhatsAppTemplateController::class, 'store'])->name('templates.store');
            Route::post('/templates/submit-all', [WhatsAppTemplateController::class, 'submitAll'])->name('templates.submit-all');
            Route::post('/templates/import', [WhatsAppTemplateController::class, 'import'])->name('templates.import');
            Route::patch('/templates/{template}', [WhatsAppTemplateController::class, 'update'])->name('templates.update');
            Route::post('/templates/{template}/submit', [WhatsAppTemplateController::class, 'submit'])->name('templates.submit');
            Route::post('/templates/{template}/sync', [WhatsAppTemplateController::class, 'sync'])->name('templates.sync');
            Route::post('/templates/{template}/duplicate', [WhatsAppTemplateController::class, 'duplicate'])->name('templates.duplicate');
            Route::post('/templates/{template}/pause', [WhatsAppTemplateController::class, 'pause'])->name('templates.pause');
            Route::post('/templates/{template}/resume', [WhatsAppTemplateController::class, 'resume'])->name('templates.resume');
            Route::delete('/templates/{template}', [WhatsAppTemplateController::class, 'destroy'])->name('templates.destroy');

            // POST throughout: a campaign can carry a file, and the count is
            // fetched while the filters change.
            Route::post('/campaigns', [WhatsAppCampaignController::class, 'store'])->name('campaigns.store');
            Route::post('/campaigns/audience', [WhatsAppCampaignController::class, 'audience'])->name('campaigns.audience');
            Route::post('/campaigns/{campaign}', [WhatsAppCampaignController::class, 'update'])->name('campaigns.update');
            Route::post('/campaigns/{campaign}/pause', [WhatsAppCampaignController::class, 'pause'])->name('campaigns.pause');
            Route::post('/campaigns/{campaign}/resume', [WhatsAppCampaignController::class, 'resume'])->name('campaigns.resume');
            Route::post('/campaigns/{campaign}/cancel', [WhatsAppCampaignController::class, 'cancel'])->name('campaigns.cancel');
            Route::post('/campaigns/{campaign}/duplicate', [WhatsAppCampaignController::class, 'duplicate'])->name('campaigns.duplicate');
            Route::delete('/campaigns/{campaign}', [WhatsAppCampaignController::class, 'destroy'])->name('campaigns.destroy');

            Route::post('/automations', [WhatsAppAutomationController::class, 'store'])->name('automations.store');
            Route::post('/automations/bulk', [WhatsAppAutomationController::class, 'bulk'])->name('automations.bulk');
            Route::post('/automations/flow', [WhatsAppAutomationController::class, 'storeFlow'])->name('automations.flow.store');
            Route::put('/automations/{automation}/flow', [WhatsAppAutomationController::class, 'updateFlow'])->name('automations.flow.update');
            Route::post('/automations/{automation}/toggle', [WhatsAppAutomationController::class, 'toggle'])->name('automations.toggle');
            Route::delete('/automations/{automation}', [WhatsAppAutomationController::class, 'destroy'])->name('automations.destroy');
        });

        Route::prefix('stores')->name('stores.')->group(function () {
            Route::get('/', [StoreController::class, 'index'])->name('index');
            Route::get('/create', [StoreController::class, 'create'])->name('create');
            // A store with no online shop, for WhatsApp / Instagram / phone brands.
            Route::post('/manual', [StoreController::class, 'storeManual'])->name('manual.store');

            Route::get('/connect/youcan/callback', [YouCanConnectionController::class, 'callback'])->name('connect.youcan.callback');
            // Shopify: the merchant saves their own app keys first, then
            // finishes in Shopify; both the authorize redirect and the
            // app's install link land on the same callback.
            Route::post('/connect/shopify', [ShopifyConnectionController::class, 'store'])->name('connect.shopify.store');
            Route::get('/connect/shopify/finish/{pending}', [ShopifyConnectionController::class, 'finish'])->name('connect.shopify.finish');
            Route::get('/connect/shopify/callback', [ShopifyConnectionController::class, 'callback'])->name('connect.shopify.callback');
            Route::get('/connect/lightfunnels/callback', [LightfunnelsConnectionController::class, 'callback'])->name('connect.lightfunnels.callback');

            // Storeep has no OAuth: the merchant pastes an access token, so
            // this POSTs the credentials straight in rather than redirecting
            // out to the platform and waiting for a callback.
            Route::post('/connect/storeep', [StoreepConnectionController::class, 'store'])->name('connect.storeep.store');

            // WooCommerce is self-hosted and has no third-party OAuth flow:
            // the merchant pastes their site URL and an API key pair, so
            // this POSTs straight in as well.
            Route::post('/connect/woocommerce', [WooCommerceConnectionController::class, 'store'])->name('connect.woocommerce.store');

            Route::get('/connect/{platform}', [StoreConnectionController::class, 'redirect'])->name('connect.redirect');

            Route::get('/{store}/connected', [StoreController::class, 'connected'])->name('connected');

            // Optional onboarding step after a store connects: pick a
            // delivery courier and the pickup city. Separate from the
            // account-wide delivery-couriers screen, which manages the same
            // accounts outside any one store's connect flow.
            Route::get('/{store}/courier', [DeliveryAccountController::class, 'create'])->name('courier');
            Route::post('/{store}/courier', [DeliveryAccountController::class, 'store'])->name('courier.store');

            // Declared before the {store} delete so the literal segment is
            // matched first. Re-enters the platform's own auth flow for a
            // store whose credentials stopped working.
            Route::get('/{store}/reconnect', [StoreController::class, 'reconnect'])->name('reconnect');

            Route::delete('/{store}', [StoreController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('delivery-couriers')->name('delivery-couriers.')->group(function () {
            Route::get('/', [DeliveryCourrierConnectionController::class, 'index'])->name('index');
            Route::get('/create', [DeliveryCourrierConnectionController::class, 'create'])->name('create');
            Route::post('/', [DeliveryCourrierConnectionController::class, 'store'])->name('store');
            Route::get('/{deliveryAccount}/connected', [DeliveryCourrierConnectionController::class, 'connected'])->name('connected');
            Route::put('/{deliveryAccount}/tariff', [DeliveryCourrierConnectionController::class, 'updateTariff'])->name('tariff.update');
            Route::delete('/{deliveryAccount}', [DeliveryCourrierConnectionController::class, 'destroy'])->name('destroy');
        });
    });

    // The scan-driven warehouse workspace (UC-16/UC-17). Sits outside the
    // 'can:manage-users' admin block above because a fulfilment agent has
    // no admin rights; 'handle-fulfilment' is its own gate.
    //
    // The data actions are XHR, not Inertia visits: a warehouse agent scans
    // a parcel every few seconds, and a full page reload per scan would
    // tear down the live camera stream between each one.
    Route::prefix('fulfillment')->name('fulfillment.')->middleware('can:handle-fulfilment')->group(function () {
        Route::get('/', [FulfillmentWebController::class, 'index'])->name('index');
        Route::get('/summary', [FulfillmentWebController::class, 'summary'])->name('summary');
        Route::get('/pending', [FulfillmentWebController::class, 'pending'])->name('pending');
        Route::post('/scan', [FulfillmentWebController::class, 'scan'])->name('scan');
        Route::post('/confirm', [FulfillmentWebController::class, 'confirm'])->name('confirm');
        Route::get('/activity', [FulfillmentWebController::class, 'activity'])->name('activity');
        Route::post('/undo', [FulfillmentWebController::class, 'undo'])->name('undo');

        // Own delivery: the parcels going out with the delivery guys, and their labels.
        Route::get('/local', [LocalDeliveryController::class, 'index'])->name('local');
        Route::get('/local/tickets', [LocalDeliveryController::class, 'tickets'])->name('tickets');
    });

    // Own delivery: the delivery guy's parcels.
    Route::prefix('delivery')->name('delivery.')->middleware('can:handle-delivery')->group(function () {
        Route::get('/', [DeliveryController::class, 'index'])->name('index');
        Route::get('/summary', [DeliveryController::class, 'summary'])->name('summary');
        Route::post('/scan', [DeliveryController::class, 'scan'])->name('scan');
        Route::post('/apply', [DeliveryController::class, 'apply'])->name('apply');
        Route::get('/activity', [DeliveryController::class, 'activity'])->name('activity');
        Route::post('/undo', [DeliveryController::class, 'undo'])->name('undo');
        Route::get('/cash', [DeliveryController::class, 'cash'])->name('cash');
        Route::get('/parcels', [DeliveryController::class, 'parcels'])->name('parcels');
    });

    Route::prefix('orders')->name('orders.')->middleware('can:use-operations-app')->group(function () {
        Route::get('/', [OrderController::class, 'index'])->name('index');
        Route::post('/sync', [OrderController::class, 'sync'])->name('sync');
        Route::post('/', [OrderController::class, 'store'])->name('store');
        Route::get('/delivery-accounts/{deliveryAccount}/cities', [OrderController::class, 'citiesForDeliveryAccount'])->name('delivery-accounts.cities');
        Route::get('/delivery-accounts/{deliveryAccount}/price', [OrderController::class, 'priceForDeliveryAccount'])->name('delivery-accounts.price');
        Route::get('/products', [OrderController::class, 'products'])->name('products');
        // Bulk routes come before the /{order} ones: matching follows
        // registration order, so /orders/bulk/status would otherwise hit
        // /orders/{order}/status with $order bound to the literal "bulk"
        // and 404 on model binding.
        Route::middleware('can:manage-users')->group(function () {
            Route::patch('/bulk/assign', [OrderController::class, 'bulkAssign'])->name('bulk-assign');
            Route::patch('/bulk/status', [OrderController::class, 'bulkStatus'])->name('bulk-status');
            Route::delete('/bulk', [OrderController::class, 'bulkDestroy'])->name('bulk-destroy');
        });

        // Fulfilment agents open a parcel's history from the parcels page,
        // so this one read is let through the use-operations-app gate; the
        // controller scopes who sees which order.
        Route::get('/{order}', [OrderController::class, 'show'])
            ->withoutMiddleware('can:use-operations-app')
            ->name('show');
        Route::patch('/{order}', [OrderController::class, 'update'])->name('update');
        Route::patch('/{order}/status', [OrderController::class, 'updateStatus'])->name('status');
        Route::post('/{order}/details', [OrderController::class, 'updateDetails'])->name('details');
        Route::post('/{order}/shipment', [OrderController::class, 'createShipment'])->name('shipment');
        Route::post('/{order}/recipient', [OrderController::class, 'changeRecipient'])->name('recipient');

        // Confirmation agents blacklist a caller mid-call, so this sits on
        // its own gate rather than in the admin block below.
        Route::post('/{order}/blacklist', [OrderController::class, 'blacklist'])
            ->middleware('can:blacklist-customers')
            ->name('blacklist');

        Route::middleware('can:manage-users')->group(function () {
            Route::patch('/{order}/assign', [OrderController::class, 'assign'])->name('assign');
            Route::delete('/{order}', [OrderController::class, 'destroy'])->name('destroy');
        });
    });

    // No use-operations-app gate: fulfilment agents track parcels too.
    // The controller scopes what each role sees.
    Route::prefix('parcels')->name('parcels.')->group(function () {
        Route::get('/', [ParcelController::class, 'index'])->name('index');
    });

    // No use-operations-app gate: fulfilment agents read the catalogue
    // too, to keep stock counts right. The controller scopes what each
    // role sees.
    Route::prefix('products')->name('products.')->group(function () {
        // Read-only: agents see the catalogue, scoped to their AgentScope
        // grants by the controller. Everything that writes sits behind
        // `manage-products` / `manage-inventory` below.
        Route::get('/', [ProductController::class, 'index'])->name('index');
        Route::get('/{product}/variants', [ProductController::class, 'variants'])->name('variants');

        Route::patch('/{product}/inventory', [ProductInventoryController::class, 'update'])
            ->middleware('can:manage-inventory')
            ->name('inventory');

        Route::middleware('can:manage-products')->group(function () {
            Route::get('/create', [ProductController::class, 'create'])->name('create');
            Route::get('/load-products', [ProductController::class, 'loadProducts'])->name('load-products');
            Route::post('/sync', [ProductController::class, 'sync'])->name('sync');
            Route::post('/', [ProductController::class, 'store'])->name('store');
            Route::get('/{product}/edit', [ProductController::class, 'edit'])->name('edit');
            Route::patch('/{product}', [ProductController::class, 'update'])->name('update');
            Route::patch('/{product}/test', [ProductController::class, 'markTest'])->name('test');
            Route::post('/variant-image', [ProductController::class, 'uploadVariantImage'])->name('variant-image');
            Route::post('/image', [ProductController::class, 'uploadImage'])->name('image');
            Route::delete('/{product}', [ProductController::class, 'destroy'])->name('destroy');
        });
    });

    // The Messages page of a business. Its JSON calls are below, outside
    // this group: the super admin and an account manager with no business
    // open use them too.
    Route::get('messages', [MessageController::class, 'index'])->middleware('can:use-messages')->name('messages.index');

    // The inbox: customers' WhatsApp chats (PRD 13.12). The page, then
    // JSON; files are served from the private disk, never from a public
    // folder. WhatsAppInbox decides who reads which chat.
    Route::prefix('inbox')->name('inbox.')->middleware('can:use-inbox')->group(function () {
        Route::get('/', [InboxController::class, 'index'])->name('index');
        Route::get('/feed', [InboxController::class, 'feed'])->name('feed');
        Route::get('/unread', [InboxController::class, 'unread'])->name('unread');
        Route::get('/chats/{chat}', [InboxController::class, 'thread'])->name('thread');
        Route::post('/chats/{chat}/send', [InboxController::class, 'send'])->middleware('throttle:60,1')->name('send');
        Route::get('/chats/{chat}/templates', [InboxController::class, 'templates'])->name('templates');
        Route::post('/chats/{chat}/templates', [InboxController::class, 'sendTemplate'])->middleware('throttle:30,1')->name('templates.send');
        Route::post('/chats/{chat}/bot', [InboxController::class, 'bot'])->name('bot');
        Route::post('/chats/{chat}/unread', [InboxController::class, 'markUnread'])->name('mark-unread');
        Route::get('/media/{message}', [InboxController::class, 'media'])->name('media');
        Route::post('/media/{message}', [InboxController::class, 'fetchMedia'])->middleware('throttle:30,1')->name('media.fetch');
    });

    Route::prefix('customers')->name('customers.')->middleware('can:use-operations-app')->group(function () {
        Route::get('/', [CustomerController::class, 'index'])->name('index');
        Route::get('/blacklist', [CustomerController::class, 'blacklist'])->name('blacklist');

        // Bulk-writing client PII across the whole business is an owner's
        // action, not an agent's — same bar as the other admin-only writes.
        // The template carries no customer data, but sits behind the same
        // gate so the feature is visible only to those who can use it.
        Route::middleware('can:manage-users')->group(function () {
            Route::get('/import/template', [CustomerController::class, 'importTemplate'])->name('import.template');
            Route::post('/import', [CustomerController::class, 'import'])->name('import');
        });
    });

    Route::prefix('commission-entries')->name('commission-entries.')->group(function () {
        Route::get('/', [CommissionEntryController::class, 'index'])->name('index');
        Route::post('/invoices', [CommissionEntryController::class, 'generateInvoice'])->name('invoices.store');
        Route::post('/invoices/from-filters', [CommissionEntryController::class, 'generateInvoicesFromFilters'])->name('invoices.from-filters');
        Route::patch('/invoices/{invoice}/paid', [CommissionEntryController::class, 'markInvoicePaid'])->name('invoices.paid');
        Route::get('/invoices/{invoice}/download', [CommissionEntryController::class, 'downloadInvoice'])->name('invoices.download');
        Route::get('/invoices/{invoice}', [CommissionEntryController::class, 'showInvoice'])->name('invoices.show');
    });

    // Finance › Cash tracking: read-only view of the cash each courier
    // account and delivery guy is holding. Settling happens elsewhere.
    Route::middleware('can:manage-users')->get('finance/cash', [CashTrackingController::class, 'index'])->name('finance.cash.index');

    Route::prefix('settlements')->name('settlements.')->middleware('can:manage-users')->group(function () {
        Route::get('/', [CourierSettlementController::class, 'index'])->name('index');
        Route::get('/expected', [CourierSettlementController::class, 'expected'])->name('expected');
        Route::post('/', [CourierSettlementController::class, 'reconcile'])->name('reconcile');
        Route::patch('/{settlement}/dispute', [CourierSettlementController::class, 'dispute'])->name('dispute');
    });

    Route::middleware('can:manage-users')->prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::post('/generate', [ReportController::class, 'generate'])->name('generate');
    });

    Route::middleware('can:manage-users')->get('profit-calculator', [ProfitCalculatorController::class, 'index'])->name('profit-calculator.index');
});

require __DIR__.'/settings.php';

// routes/webhooks.php is deliberately NOT required here — it is registered
// in bootstrap/app.php with no middleware, so inbound platform webhooks skip
// the session/cookie/Inertia stack entirely.
