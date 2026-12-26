<?php

use App\Enums\WhatsAppCampaignStatus;
use App\Models\Customer;
use App\Models\CustomerBlacklistEntry;
use App\Models\CustomerOptout;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppCampaignSender;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use App\Services\Operations\WhatsApp\WhatsAppOptoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function campaignCustomer(int $businessId, string $phone, array $overrides = []): Customer
{
    return Customer::withoutGlobalScopes()->create([
        'business_id' => $businessId,
        'name' => 'Salma Idrissi',
        'phone' => $phone,
        'phone_hash' => hash('sha256', $phone),
        'city' => 'Rabat',
        'last_order_at' => now()->subDays(10),
        ...$overrides,
    ]);
}

function marketingTemplate(WhatsAppAccount $account, array $overrides = []): WhatsAppTemplate
{
    return waTemplate($account, [
        'name' => 'promo',
        'category' => 'marketing',
        'body' => 'Bonjour {{customer_name}}, -20% sur {{product}}',
        'buttons' => [
            ['type' => 'quick_reply', 'text' => 'Je commande', 'payload' => 'confirm'],
            ['type' => 'quick_reply', 'text' => 'Stop', 'payload' => 'cancel'],
        ],
        ...$overrides,
    ]);
}

function campaignForm(WhatsAppAccount $account, WhatsAppTemplate $template, array $overrides = []): array
{
    return [
        'action' => 'launch',
        'whatsapp_account_id' => $account->id,
        'name' => 'Soldes',
        'template_id' => $template->id,
        'variables' => [
            'customer_name' => ['source' => 'first_name', 'text' => 'client'],
            'product' => ['source' => 'text', 'text' => 'les montres'],
        ],
        'audience_type' => 'customers',
        'audience' => [],
        'respect_quiet_hours' => false,
        'when' => 'now',
        ...$overrides,
    ];
}

/** @return array{0: User, 1: WhatsAppAccount, 2: WhatsAppTemplate} */
function campaignSetup(array $account = []): array
{
    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['last_synced_at' => now(), ...$account]);

    return [$user, $account, marketingTemplate($account)];
}

function sendCampaigns(): int
{
    return app(WhatsAppCampaignSender::class)->run(30);
}

function campaignReply(WhatsAppAccount $account, array $message, string $from = '212611111111'): void
{
    app(WhatsAppInboundHandler::class)->handleMessage($account, ['id' => 'wamid.in.'.uniqid('', true), 'from' => $from, ...$message]);
}

test('a launched campaign sends the mapped template to every customer and finishes', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    campaignCustomer($user->business_id, '0622222222', ['name' => '']);

    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template))->assertRedirect()->assertSessionHasNoErrors();

    $campaign = WhatsAppCampaign::sole();
    expect($campaign->status)->toBe(WhatsAppCampaignStatus::SENDING)->and($campaign->recipients_count)->toBe(2);

    expect(sendCampaigns())->toBe(2)
        ->and($campaign->refresh()->status)->toBe(WhatsAppCampaignStatus::DONE)
        ->and($campaign->finished_at)->not->toBeNull()
        ->and(WhatsAppMessage::pluck('body')->all())->toBe(['Bonjour Salma, -20% sur les montres', 'Bonjour client, -20% sur les montres']);

    // The buttons carry the campaign, never "confirm" or "cancel".
    Http::assertSent(fn (Request $r) => $r['to'] === '212611111111'
        && $r['template']['components'][1]['parameters'][0]['payload'] === "campaign:{$campaign->id}:0");

    expect(sendCampaigns())->toBe(0);
});

test('blacklisted and opted-out customers are left out of the count and the send', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    campaignCustomer($user->business_id, '0622222222', ['is_blacklisted' => true]);
    campaignCustomer($user->business_id, '0633333333');
    campaignCustomer($user->business_id, '0644444444');
    campaignCustomer(makeBusinessUser()->business_id, '0655555555');
    CustomerBlacklistEntry::create(['business_id' => $user->business_id, 'phone_hash' => hash('sha256', '0633333333'), 'phone_encrypted' => '0633333333']);
    app(WhatsAppOptoutService::class)->record($user->business_id, '212644444444', 'reply');

    $this->actingAs($user)->postJson('/whatsapp/campaigns/audience', ['audience_type' => 'customers'])
        ->assertOk()
        ->assertJson(['matched' => 4, 'blacklisted' => 2, 'opted_out' => 1, 'recipients' => 1]);

    $this->post('/whatsapp/campaigns', campaignForm($account, $template));

    expect(sendCampaigns())->toBe(1);
});

test('filters narrow the audience', function (array $audience, int $expected) {
    $user = makeBusinessUser();
    $store = makeStore($user->business_id);
    campaignCustomer($user->business_id, '0611111111', ['city' => 'Casablanca', 'delivered_orders_count' => 2]);
    campaignCustomer($user->business_id, '0622222222', ['last_order_at' => now()->subDays(200)]);
    campaignCustomer($user->business_id, '0633333333', ['last_order_at' => null]);
    makeOrder($user->business_id, ['store_id' => $store->id, 'customer_phone' => '0622222222', 'customer_phone_hash' => hash('sha256', '0622222222')]);

    if (isset($audience['store_ids'])) {
        $audience['store_ids'] = [$store->id];
    }

    $this->actingAs($user)->postJson('/whatsapp/campaigns/audience', ['audience_type' => 'customers', 'audience' => $audience])
        ->assertOk()
        ->assertJsonPath('recipients', $expected);
})->with([
    'none' => [[], 3],
    'city' => [['cities' => ['Casablanca']], 1],
    'store' => [['store_ids' => []], 1],
    'delivered' => [['delivered' => true], 1],
    'ordered lately' => [['last_order' => 'within', 'days' => 90], 1],
    'gone quiet' => [['last_order' => 'before', 'days' => 90], 1],
]);

test('an uploaded list is cleaned, and foreign numbers are refused', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    CustomerOptout::create(['business_id' => $user->business_id, 'phone_hash' => hash('sha256', '0644444444'), 'source' => 'reply', 'opted_out_at' => now()]);

    // Semicolons, Windows-1252, a lost leading zero: Excel in French.
    $csv = mb_convert_encoding("Nom;Téléphone;Ville\nSalma;06 11 11 11 11;Fès\nOmar;+212622222222;\nSalma;0611111111;\nZaid;33612345678;\nAya;644444444;\n\n", 'Windows-1252', 'UTF-8');
    $file = fn () => UploadedFile::fake()->createWithContent('list.csv', $csv);

    $this->actingAs($user)->post('/whatsapp/campaigns/audience', ['audience_type' => 'file', 'file' => $file()])
        ->assertOk()
        ->assertJson(['matched' => 5, 'invalid' => 1, 'duplicates' => 1, 'opted_out' => 1, 'recipients' => 2]);

    $this->post('/whatsapp/campaigns', campaignForm($account, $template, ['audience_type' => 'file', 'file' => $file()]))->assertSessionHasNoErrors();

    $recipient = WhatsAppCampaignRecipient::orderBy('id')->first();
    expect($recipient->phone)->toBe('0611111111')
        ->and($recipient->city)->toBe('Fès')
        ->and($recipient->getRawOriginal('phone'))->not->toContain('0611111111')
        ->and(sendCampaigns())->toBe(2);
});

test('a list without a phone column says so', function () {
    $this->actingAs(makeBusinessUser())
        ->postJson('/whatsapp/campaigns/audience', ['audience_type' => 'file', 'file' => UploadedFile::fake()->createWithContent('l.csv', "nom,ville\nA,B\n")])
        ->assertJsonValidationErrors('file');
});

test('launching needs an approved marketing template, filled variables and somebody to write to', function (Closure $change, string $error) {
    [$user, $account, $template] = campaignSetup();
    $form = $change(campaignForm($account, $template), $account, $user);

    $this->actingAs($user)->post('/whatsapp/campaigns', $form)->assertSessionHasErrors($error);
    expect(WhatsAppCampaign::count())->toBe(0);
})->with([
    'utility template' => [fn (array $f, WhatsAppAccount $a) => [...$f, 'template_id' => waTemplate($a)->id], 'template_id'],
    'unapproved template' => [fn (array $f, WhatsAppAccount $a) => [...$f, 'template_id' => marketingTemplate($a, ['name' => 'x', 'status' => 'pending'])->id], 'template_id'],
    'empty variable' => [fn (array $f) => [...$f, 'variables' => ['customer_name' => ['source' => 'first_name', 'text' => 'client']]], 'variables.product.text'],
    'past time' => [fn (array $f) => [...$f, 'when' => 'later', 'scheduled_at' => '2020-01-01T10:00'], 'scheduled_at'],
    'nobody' => [fn (array $f) => $f, 'audience'],
]);

test('a scheduled campaign waits for its time on the merchant clock, then takes its audience', function () {
    fakeMetaOk();
    $this->travelTo('2026-07-01 08:00:00');
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');

    // Morocco is UTC+1: 10:00 there is 09:00 UTC.
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template, ['when' => 'later', 'scheduled_at' => '2026-07-01T10:00']));
    $campaign = WhatsAppCampaign::sole();
    expect($campaign->scheduled_at->toDateTimeString())->toBe('2026-07-01 09:00:00')->and(sendCampaigns())->toBe(0);

    campaignCustomer($user->business_id, '0622222222');
    $this->travelTo('2026-07-01 09:00:30');

    expect(sendCampaigns())->toBe(2)->and($campaign->refresh()->recipients_count)->toBe(2);
});

test('the daily limit spreads a campaign over days and leaves room for orders', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup(['messaging_tier' => 'TIER_50']);
    foreach (range(10, 59) as $n) {
        campaignCustomer($user->business_id, "06111111{$n}");
    }
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));

    expect(sendCampaigns())->toBe(45)
        ->and(sendCampaigns())->toBe(0)
        ->and(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::SENDING);

    $this->get('/whatsapp/campaigns/'.WhatsAppCampaign::sole()->id)
        ->assertInertia(fn ($page) => $page->where('holding.reason', 'daily_limit')->where('campaign.funnel.pending', 5));

    $this->travel(25)->hours();
    expect(sendCampaigns())->toBe(5)->and(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::DONE);
});

test('quiet hours hold a campaign that respects them', function () {
    fakeMetaOk();
    $this->travelTo('2026-07-01 22:30:00');
    [$user, $account, $template] = campaignSetup(['quiet_start' => '22:00', 'quiet_end' => '08:00']);
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template, ['respect_quiet_hours' => true]));

    expect(sendCampaigns())->toBe(0);
    $this->travelTo('2026-07-02 07:01:00');
    expect(sendCampaigns())->toBe(1);
});

test('pause stops it, resume continues, cancel ends it', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    $url = '/whatsapp/campaigns/'.WhatsAppCampaign::sole()->id;

    $this->post("$url/pause");
    expect(sendCampaigns())->toBe(0);
    $this->post("$url/resume");
    expect(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::SENDING);
    $this->post("$url/cancel");
    expect(sendCampaigns())->toBe(0)->and(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::CANCELLED);
    $this->post("$url/resume");
    expect(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::CANCELLED);
});

test('repeated refusals from Meta pause it, and those people are tried again', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190]], 401)]);
    [$user, $account, $template] = campaignSetup();
    foreach (range(10, 17) as $n) {
        campaignCustomer($user->business_id, "06111111{$n}");
    }
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));

    expect(sendCampaigns())->toBe(5)
        ->and(WhatsAppCampaign::sole()->only(['status', 'pause_reason']))->toBe(['status' => WhatsAppCampaignStatus::PAUSED, 'pause_reason' => 'errors'])
        ->and(WhatsAppCampaignRecipient::where('status', 'pending')->count())->toBe(8);
});

test('a withdrawn template or a disconnected number pauses it', function (Closure $break, string $reason) {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    $break($account, $template);

    expect(sendCampaigns())->toBe(0)->and(WhatsAppCampaign::sole()->pause_reason)->toBe($reason);
})->with([
    'template' => [fn (WhatsAppAccount $a, WhatsAppTemplate $t) => $t->update(['status' => 'paused']), 'template'],
    'number' => [fn (WhatsAppAccount $a) => $a->update(['status' => 'token_invalid']), 'number'],
]);

test('a button tap counts for the campaign and leaves an open order alone', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $order = makeOrder($user->business_id, ['customer_phone' => '0611111111', 'customer_phone_hash' => hash('sha256', '0611111111')]);
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    sendCampaigns();
    $sent = WhatsAppMessage::where('direction', 'out')->sole();
    $campaign = WhatsAppCampaign::sole();

    app(WhatsAppInboundHandler::class)->handleStatus(['id' => $sent->meta_message_id, 'status' => 'read']);
    campaignReply($account, ['type' => 'button', 'context' => ['id' => $sent->meta_message_id], 'button' => ['text' => 'Je commande', 'payload' => "campaign:{$campaign->id}:0"]]);

    expect($order->refresh()->confirmation_status->value)->toBe('new')
        ->and(WhatsAppMessage::where('direction', 'in')->sole()->only(['order_id', 'campaign_id']))->toBe(['order_id' => null, 'campaign_id' => $campaign->id]);

    $this->get("/whatsapp/campaigns/{$campaign->id}?view=replied")->assertInertia(fn ($page) => $page
        ->component('whatsapp/campaign')
        ->where('campaign.funnel', ['pending' => 0, 'sent' => 1, 'delivered' => 1, 'read' => 1, 'replied' => 1, 'failed' => 0, 'skipped' => 0, 'opted_out' => 0])
        ->where('clicks', [['text' => 'Je commande', 'count' => 1], ['text' => 'Stop', 'count' => 0]])
        ->where('recipients.data.0.status', 'read')
        ->where('recipients.data.0.reply', 'Je commande'));
});

test('writing STOP opts out once, is answered, and holds for the next campaign', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    sendCampaigns();

    // No quote: it is matched by being the answer to our last message.
    campaignReply($account, ['type' => 'text', 'text' => ['body' => 'STOP !']]);
    campaignReply($account, ['type' => 'text', 'text' => ['body' => 'stop']]);

    expect(CustomerOptout::count())->toBe(1)
        ->and(WhatsAppCampaignRecipient::sole()->opted_out_at)->not->toBeNull()
        ->and(WhatsAppMessage::where('direction', 'out')->where('type', 'text')->count())->toBe(1);

    $this->post('/whatsapp/campaigns', campaignForm($account, $template))->assertSessionHasErrors('audience');
});

test('someone who opts out after the launch is skipped', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    app(WhatsAppOptoutService::class)->record($user->business_id, '0611111111', 'reply');

    expect(sendCampaigns())->toBe(0)
        ->and(WhatsAppCampaignRecipient::sole()->status)->toBe('skipped')
        ->and(WhatsAppCampaign::sole()->status)->toBe(WhatsAppCampaignStatus::DONE);
});

test('turning offers off inside WhatsApp opts out too', function () {
    fakeMetaOk();
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    sendCampaigns();

    app(WhatsAppInboundHandler::class)->handleStatus(['id' => WhatsAppMessage::sole()->meta_message_id, 'status' => 'failed', 'errors' => [['code' => 131050, 'title' => 'User opted out']]]);

    expect(CustomerOptout::sole()->source)->toBe('meta');
});

test('STOP is recognised in three languages, and only when that is all they say', function (string $text, bool $stop) {
    expect(app(WhatsAppOptoutService::class)->isStop($text))->toBe($stop);
})->with([
    ['Stop', true], ['STOP svp.', true], ['Arrêtez', true], ['se désabonner', false], ['désabonner', true],
    ['Ne plus recevoir', true], ['Stop promotions', true], ['توقف', true], ['إلغاء الاشتراك', true], ['unsubscribe please', true],
    ['stop je veux changer la taille', false], ['Annuler', false], ['non', false], ['merci', false], ['', false],
]);

test('a draft can be saved, edited, duplicated and deleted', function () {
    [$user, $account, $template] = campaignSetup();
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template, [
        'action' => 'draft', 'template_id' => null, 'variables' => [], 'audience_type' => 'file',
        'file' => UploadedFile::fake()->createWithContent('l.csv', "phone\n0611111111\n"),
    ]))->assertSessionHasNoErrors();
    $draft = WhatsAppCampaign::sole();
    $url = "/whatsapp/campaigns/{$draft->id}";
    expect($draft->status)->toBe(WhatsAppCampaignStatus::DRAFT)->and($draft->recipients_count)->toBe(1);

    // Saving again without a file keeps the list.
    $this->post($url, campaignForm($account, $template, ['action' => 'draft', 'name' => 'Été', 'audience_type' => 'file']))->assertSessionHasNoErrors();
    expect($draft->refresh()->name)->toBe('Été')->and($draft->recipients()->count())->toBe(1);
    $this->get("$url/edit")->assertInertia(fn ($page) => $page->component('whatsapp/campaign-wizard')->where('campaign.name', 'Été'));

    $this->post("$url/duplicate");
    expect(WhatsAppCampaign::latest('id')->first()->recipients()->sole()->phone)->toBe('0611111111');

    $this->delete($url);
    expect(WhatsAppCampaign::count())->toBe(1);
});

test('a running campaign can no longer be edited or deleted', function () {
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    $url = '/whatsapp/campaigns/'.WhatsAppCampaign::sole()->id;

    $this->post($url, campaignForm($account, $template, ['name' => 'Autre']));
    expect(WhatsAppCampaign::sole()->name)->toBe('Soldes');
    $this->get("$url/edit")->assertRedirect($url);
    $this->delete($url)->assertStatus(422);
});

test('another business cannot reach a campaign', function () {
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));
    $url = '/whatsapp/campaigns/'.WhatsAppCampaign::sole()->id;

    $this->actingAs(makeBusinessUser());
    expect($this->get($url)->status())->toBeIn([403, 404])
        ->and($this->post("$url/cancel")->status())->toBeIn([403, 404])
        ->and(WhatsAppCampaign::withoutGlobalScopes()->sole()->status)->toBe(WhatsAppCampaignStatus::SENDING);
});

test('the list shows each campaign with its progress', function () {
    [$user, $account, $template] = campaignSetup();
    campaignCustomer($user->business_id, '0611111111');
    $this->actingAs($user)->post('/whatsapp/campaigns', campaignForm($account, $template));

    $this->get('/whatsapp/campaigns')->assertInertia(fn ($page) => $page
        ->component('whatsapp/campaigns', false)
        ->where('campaigns.data.0.name', 'Soldes')
        ->where('campaigns.data.0.funnel.pending', 1)
        ->where('hasTemplate', true));
});
