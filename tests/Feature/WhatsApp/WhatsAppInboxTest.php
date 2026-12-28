<?php

use App\Jobs\Shopify\HandleCustomerRedactJob;
use App\Jobs\WhatsApp\AnswerWhatsAppMessageJob;
use App\Jobs\WhatsApp\FetchWhatsAppMediaJob;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use App\Services\Operations\WhatsApp\WhatsAppMediaStore;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use App\Services\Operations\WhatsApp\WhatsAppOptoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    fakeMetaOk();
    $this->admin = makeBusinessUser();
    $this->account = waAccount($this->admin->business_id);
});

/** The customer writes; the chat it lands in. */
function inboxReceives(WhatsAppAccount $account, array $message = [], string $from = '212611111111', ?string $name = 'Salma B'): WhatsAppChat
{
    app(WhatsAppInboundHandler::class)->handleValue($account, [
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => $name]]],
        'messages' => [[
            'from' => $from,
            'id' => 'wamid.in.'.uniqid('', true),
            'timestamp' => (string) now()->getTimestamp(),
            'type' => 'text',
            'text' => ['body' => 'Salam, fin wslat la commande ?'],
            ...$message,
        ]],
    ]);

    return WhatsAppChat::withoutGlobalScopes()
        ->where('customer_phone_hash', WhatsAppOptoutService::hash($from))
        ->where('whatsapp_account_id', $account->id)
        ->firstOrFail();
}

function inboxAgent(int $businessId): User
{
    return User::factory()->create(['business_id' => $businessId, 'role' => 'confirmation_agent']);
}

test('a customer message opens a chat, unread, under the name of the customer', function () {
    $chat = inboxReceives($this->account);
    inboxReceives($this->account, ['text' => ['body' => 'Allo ?']]);

    expect($chat->refresh()->unread_count)->toBe(2)
        ->and($chat->customer_name)->toBe('Salma B')
        ->and(WhatsAppChat::count())->toBe(1)
        ->and(DB::table('whatsapp_chats')->value('customer_name'))->not->toContain('Salma')
        ->and(DB::table('whatsapp_chats')->value('customer_phone'))->not->toContain('611111111');

    $this->actingAs($this->admin)->get('/inbox')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('inbox/index')
        ->where('numbers', 1)
        ->where('chats.0.name', 'Salma B')
        ->where('chats.0.phone', '0611111111')
        ->where('chats.0.unread', 2)
        ->where('chats.0.preview.body', 'Allo ?')
        ->where('inboxUnread', 1));
});

test('opening a chat reads it and shows what was new', function () {
    $chat = inboxReceives($this->account);

    $this->actingAs($this->admin)->getJson("/inbox/chats/{$chat->id}")
        ->assertOk()
        ->assertJsonPath('messages.0.body', 'Salam, fin wslat la commande ?')
        ->assertJsonPath('messages.0.source', 'customer')
        ->assertJsonPath('first_unread_id', $chat->messages()->value('id'))
        ->assertJsonPath('unread', 0)
        ->assertJsonPath('blocked', null);

    expect($chat->refresh()->unread_count)->toBe(0);

    $this->postJson("/inbox/chats/{$chat->id}/unread")->assertJsonPath('unread', 1);
});

test('older messages load page by page', function () {
    $chat = inboxReceives($this->account);

    foreach (range(1, 45) as $i) {
        inboxReceives($this->account, ['text' => ['body' => "m{$i}"]]);
    }

    $first = $this->actingAs($this->admin)->getJson("/inbox/chats/{$chat->id}")->assertJsonCount(40, 'messages')->assertJsonPath('has_more', true);
    $oldest = $first->json('messages.0.id');

    $this->getJson("/inbox/chats/{$chat->id}?before={$oldest}")
        ->assertJsonCount(6, 'messages')
        ->assertJsonPath('has_more', false);
});

test('a person answers: sent to Meta, signed, and the bot steps back', function () {
    $chat = inboxReceives($this->account);

    $this->actingAs($this->admin)->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'k1', 'body' => 'Demain inchallah'])
        ->assertOk()
        ->assertJsonPath('message.body', 'Demain inchallah')
        ->assertJsonPath('message.status', 'sent')
        ->assertJsonPath('message.author', $this->admin->name)
        ->assertJsonPath('message.source', 'person')
        ->assertJsonPath('bot_paused', true);

    Http::assertSent(fn (ClientRequest $r) => ($r['type'] ?? null) === 'text' && $r['to'] === '212611111111' && $r['text']['body'] === 'Demain inchallah');

    expect($chat->refresh()->unread_count)->toBe(0)->and($chat->botPaused())->toBeTrue();
});

test('the same key never sends twice', function () {
    $chat = inboxReceives($this->account);
    $this->actingAs($this->admin);

    $first = $this->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'same', 'body' => 'Bonjour'])->json('message.id');
    $second = $this->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'same', 'body' => 'Bonjour'])->assertOk()->json('message.id');

    expect($second)->toBe($first)
        ->and(WhatsAppMessage::where('direction', 'out')->count())->toBe(1);
});

test('a refused message says so and leaves the bot on', function () {
    $chat = inboxReceives($this->account);
    Http::swap(new Factory);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Nope', 'code' => 190]], 401)]);

    $this->actingAs($this->admin)->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'k', 'body' => 'Bonjour'])
        ->assertOk()
        ->assertJsonPath('message.status', 'failed')
        ->assertJsonPath('message.error', __('The WhatsApp access has expired. An admin can replace the token in WhatsApp.'))
        ->assertJsonPath('bot_paused', false);
});

test('free text is refused after 24 hours, a template is not', function () {
    $order = makeOrder($this->admin->business_id, ['reference' => 'EF-77', 'customer_phone' => '0611111111', 'customer_phone_hash' => hash('sha256', '0611111111')]);
    $template = waTemplate($this->account);
    waTemplate($this->account, ['name' => 'draft_one', 'status' => 'draft', 'meta_template_id' => 'tpl-2']);
    $chat = inboxReceives($this->account);
    $this->actingAs($this->admin);

    $this->travel(25)->hours();

    $this->getJson("/inbox/chats/{$chat->id}")->assertJsonPath('window_until', null)->assertJsonPath('orders.0.reference', 'EF-77');
    $this->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'a', 'body' => 'Bonjour'])->assertStatus(422);

    $this->getJson("/inbox/chats/{$chat->id}/templates")
        ->assertJsonCount(1, 'templates')
        ->assertJsonPath('order', 'EF-77')
        ->assertJsonPath('templates.0.body', 'Bonjour Jane, confirmez EF-77 ?');

    $this->postJson("/inbox/chats/{$chat->id}/templates", ['key' => 'b', 'template_id' => $template->id])
        ->assertOk()
        ->assertJsonPath('message.type', 'template')
        ->assertJsonPath('message.status', 'sent');

    expect(WhatsAppMessage::where('type', 'template')->value('order_id'))->toBe($order->id);
});

test('a template with variables needs an order, an offer needs consent', function () {
    $chat = inboxReceives($this->account);
    $needsOrder = waTemplate($this->account);
    waTemplate($this->account, ['name' => 'hello', 'body' => 'Bonjour, une question ?', 'buttons' => null, 'meta_template_id' => 'tpl-2']);
    $offer = waTemplate($this->account, ['name' => 'offer', 'body' => 'Promo', 'category' => 'marketing', 'meta_template_id' => 'tpl-3']);
    $this->actingAs($this->admin);

    $this->getJson("/inbox/chats/{$chat->id}/templates")->assertJsonCount(2, 'templates')->assertJsonPath('order', null);
    $this->postJson("/inbox/chats/{$chat->id}/templates", ['key' => 'x', 'template_id' => $needsOrder->id])->assertStatus(422);

    app(WhatsAppOptoutService::class)->record($this->admin->business_id, '0611111111', 'reply');

    $this->getJson("/inbox/chats/{$chat->id}/templates")->assertJsonCount(1, 'templates');
    $this->postJson("/inbox/chats/{$chat->id}/templates", ['key' => 'y', 'template_id' => $offer->id])->assertStatus(422);
});

test('a disconnected number cannot write', function () {
    $chat = inboxReceives($this->account);
    $this->account->update(['status' => 'disconnected']);

    $this->actingAs($this->admin)->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'a', 'body' => 'Bonjour'])->assertStatus(422);
    expect($this->getJson("/inbox/chats/{$chat->id}")->json('blocked'))->not->toBeNull();
});

test('an agent reads and answers only the customers of their own orders', function () {
    $agent = inboxAgent($this->admin->business_id);
    $hash = hash('sha256', '0611111111');
    makeOrder($this->admin->business_id, ['reference' => 'MINE-1', 'customer_phone' => '0611111111', 'customer_phone_hash' => $hash, 'assigned_agent_id' => $agent->id]);
    makeOrder($this->admin->business_id, ['reference' => 'THEIRS-1', 'customer_phone' => '0611111111', 'customer_phone_hash' => $hash]);
    $mine = inboxReceives($this->account);
    $other = inboxReceives($this->account, [], '212622222222', 'Karim');
    $file = WhatsAppMessage::where('chat_id', $other->id)->first();

    $this->actingAs($agent)->get('/inbox')->assertOk()->assertInertia(fn (Assert $page) => $page->has('chats', 1)->where('chats.0.id', $mine->id)->where('inboxUnread', 1));
    $this->getJson("/inbox/chats/{$mine->id}")->assertOk()->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.reference', 'MINE-1');
    $this->postJson("/inbox/chats/{$mine->id}/send", ['key' => 'a', 'body' => 'Bonjour'])->assertOk();

    foreach (["/inbox/chats/{$other->id}", "/inbox/chats/{$other->id}/templates", "/inbox/media/{$file->id}"] as $url) {
        $this->getJson($url)->assertNotFound();
    }

    foreach (['send', 'templates', 'bot', 'unread'] as $action) {
        $this->postJson("/inbox/chats/{$other->id}/{$action}", ['key' => 'b', 'body' => 'x', 'template_id' => 1, 'paused' => true])->assertNotFound();
    }

    $this->getJson("/inbox/feed?chat={$other->id}")->assertOk()->assertJsonPath('thread', null)->assertJsonCount(1, 'chats');
    $this->getJson('/inbox/feed?search=karim')->assertJsonCount(0, 'chats');
    $this->getJson('/inbox/feed?search=THEIRS')->assertJsonCount(0, 'chats');
});

test('another business and the other roles stay out', function () {
    $chat = inboxReceives($this->account);
    $stranger = makeBusinessUser();

    $this->actingAs($stranger)->getJson("/inbox/chats/{$chat->id}")->assertNotFound();
    $this->getJson('/inbox/feed')->assertJsonCount(0, 'chats');

    foreach (['fulfilment_agent', 'delivery_guy'] as $role) {
        $this->actingAs(User::factory()->create(['business_id' => $this->admin->business_id, 'role' => $role]))->get('/inbox')->assertForbidden();
    }
});

test('the feed brings what is new and what changed', function () {
    $chat = inboxReceives($this->account);
    $this->actingAs($this->admin);
    $message = app(WhatsAppMessenger::class)->sendText($this->account, null, '0611111111', 'Bonjour');
    $since = now()->addSeconds(5)->toIso8601String();
    $this->travel(10)->seconds();

    $this->getJson("/inbox/feed?chat={$chat->id}&after={$message->id}&since=".urlencode($since))->assertJsonCount(0, 'thread.messages');

    app(WhatsAppInboundHandler::class)->handleStatus(['id' => $message->meta_message_id, 'status' => 'read']);
    inboxReceives($this->account, ['text' => ['body' => 'Merci']]);

    $this->getJson("/inbox/feed?chat={$chat->id}&seen=1&after={$message->id}&since=".urlencode($since))
        ->assertJsonCount(2, 'thread.messages')
        ->assertJsonPath('thread.messages.0.status', 'read')
        ->assertJsonPath('thread.messages.1.body', 'Merci')
        ->assertJsonPath('unread', 0);
});

test('search finds a name, a phone and an order; the unread filter works', function () {
    makeOrder($this->admin->business_id, ['reference' => 'EF-9', 'customer_name' => 'Hélène Alaoui', 'customer_phone' => '0611111111', 'customer_phone_hash' => hash('sha256', '0611111111')]);
    $chat = inboxReceives($this->account);
    $other = inboxReceives($this->account, [], '212622222222', 'محمد');
    $other->update(['unread_count' => 0]);
    $this->actingAs($this->admin);

    foreach (['helene', '06 11 11', '+212611', 'EF-9'] as $search) {
        $this->getJson('/inbox/feed?search='.urlencode($search))->assertJsonCount(1, 'chats')->assertJsonPath('chats.0.id', $chat->id);
    }

    $this->getJson('/inbox/feed?search='.urlencode('محمد'))->assertJsonCount(1, 'chats')->assertJsonPath('chats.0.id', $other->id);
    $this->getJson('/inbox/feed?search=nobody')->assertJsonCount(0, 'chats');
    $this->getJson('/inbox/feed?unread=1')->assertJsonCount(1, 'chats')->assertJsonPath('chats.0.id', $chat->id);
});

test('customers who never wrote are not listed, but can be found', function () {
    app(WhatsAppMessenger::class)->sendText($this->account, null, '0633333333', 'Votre colis arrive');

    $this->actingAs($this->admin)->getJson('/inbox/feed')->assertJsonCount(0, 'chats');
    $this->getJson('/inbox/feed?search=0633333333')->assertJsonCount(1, 'chats');
});

test('the keyword bot stays out of a chat a person answered, until told otherwise', function () {
    Bus::fake([AnswerWhatsAppMessageJob::class]);
    WhatsAppAutomation::withoutGlobalScopes()->create([
        'business_id' => $this->admin->business_id,
        'whatsapp_account_id' => $this->account->id,
        'name' => 'Prix',
        'trigger' => 'message_received',
        'is_active' => true,
        'flow' => ['nodes' => [['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received', 'keywords' => ['prix'], 'match' => 'contains']]], 'edges' => []],
    ]);
    $chat = inboxReceives($this->account, ['text' => ['body' => 'prix']]);
    Bus::assertDispatchedAfterResponseTimes(AnswerWhatsAppMessageJob::class, 1);

    $this->actingAs($this->admin)->postJson("/inbox/chats/{$chat->id}/send", ['key' => 'a', 'body' => '199 DH'])->assertOk();
    inboxReceives($this->account, ['text' => ['body' => 'prix']]);
    Bus::assertDispatchedAfterResponseTimes(AnswerWhatsAppMessageJob::class, 1);

    $this->postJson("/inbox/chats/{$chat->id}/bot", ['paused' => false])->assertJsonPath('bot_paused', false);
    inboxReceives($this->account, ['text' => ['body' => 'prix']]);
    Bus::assertDispatchedAfterResponseTimes(AnswerWhatsAppMessageJob::class, 2);
});

test('a voice message is copied from Meta and played from here', function () {
    Http::swap(new Factory);
    Http::fake([
        'graph.facebook.com/*/media-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp/1', 'mime_type' => 'audio/ogg; codecs=opus', 'file_size' => 5]),
        'lookaside.fbsbx.com/*' => Http::response('VOICE'),
        'graph.facebook.com/*' => Http::response(['success' => true]),
    ]);
    Queue::fake([FetchWhatsAppMediaJob::class]);

    $chat = inboxReceives($this->account, ['type' => 'audio', 'audio' => ['id' => 'media-1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]]);
    $message = $chat->messages()->first();
    expect($message->media_state)->toBe('pending');
    Queue::assertPushed(FetchWhatsAppMediaJob::class, 1);

    (new FetchWhatsAppMediaJob($message->id))->handle(app(WhatsAppMediaStore::class));
    $message->refresh();

    expect($message->media_state)->toBe('ready')->and($message->media_mime)->toBe('audio/ogg');
    Storage::disk('local')->assertExists($message->media_path);
    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'lookaside') && $r->hasHeader('Authorization', 'Bearer token'));

    $this->actingAs($this->admin)->get("/inbox/media/{$message->id}")
        ->assertOk()
        ->assertHeader('Content-Type', 'audio/ogg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('the token never goes to an address that is not Meta', function () {
    Http::swap(new Factory);
    Http::fake([
        'graph.facebook.com/*/media-1' => Http::response(['url' => 'https://fbsbx.com.evil.test/x', 'mime_type' => 'image/jpeg']),
        '*' => Http::response(['success' => true]),
    ]);
    Queue::fake([FetchWhatsAppMediaJob::class]);
    $message = inboxReceives($this->account, ['type' => 'image', 'image' => ['id' => 'media-1', 'caption' => 'Mon reçu']])->messages()->first();

    $job = new FetchWhatsAppMediaJob($message->id);
    expect(fn () => $job->handle(app(WhatsAppMediaStore::class)))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'evil'));

    $job->failed(null);
    expect($message->refresh()->media_state)->toBe('failed')->and($message->body)->toBe('Mon reçu');

    $this->actingAs($this->admin)->postJson("/inbox/media/{$message->id}")->assertJsonPath('message.media.state', 'pending');
    Queue::assertPushed(FetchWhatsAppMediaJob::class, 2);
});

test('a customer document is only ever downloaded', function () {
    Queue::fake([FetchWhatsAppMediaJob::class]);
    $message = inboxReceives($this->account, ['type' => 'document', 'document' => ['id' => 'm', 'mime_type' => 'text/html', 'filename' => 'a/b.html']])->messages()->first();
    Storage::disk('local')->put('whatsapp/1/x.bin', '<script>alert(1)</script>');
    $message->forceFill(['media_path' => 'whatsapp/1/x.bin', 'media_state' => 'ready'])->save();

    $response = $this->actingAs($this->admin)->get("/inbox/media/{$message->id}")->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')->toContain('a-b.html');
});

test('a photo is uploaded to Meta, then sent', function () {
    Http::swap(new Factory);
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => 'up-1']),
        'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
    ]);
    $chat = inboxReceives($this->account);

    $response = $this->actingAs($this->admin)->post("/inbox/chats/{$chat->id}/send", ['key' => 'p', 'body' => 'Voici', 'image' => UploadedFile::fake()->image('a.jpg', 40, 30)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('message.media.state', 'ready');

    Http::assertSent(fn (ClientRequest $r) => ! $r->isMultipart() && ($r['image'] ?? null) === ['id' => 'up-1', 'caption' => 'Voici']);
    $this->get($response->json('message.media.url'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    $this->post("/inbox/chats/{$chat->id}/send", ['key' => 'q', 'image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
});

test('a link from an order opens its chat', function () {
    $order = makeOrder($this->admin->business_id, ['customer_phone' => '0611111111', 'customer_phone_hash' => hash('sha256', '0611111111')]);
    $chat = inboxReceives($this->account);

    $this->actingAs($this->admin)->get("/inbox?order={$order->id}")->assertInertia(fn (Assert $page) => $page->where('openChat', $chat->id));
    $this->get('/inbox?order=999999')->assertInertia(fn (Assert $page) => $page->where('openChat', null));
});

test('forgetting a customer removes the chat, the words and the files', function () {
    $store = makeStore($this->admin->business_id);
    $chat = inboxReceives($this->account);
    $message = $chat->messages()->first();
    Storage::disk('local')->put('whatsapp/1/x.jpg', 'x');
    $message->forceFill(['media_path' => 'whatsapp/1/x.jpg', 'media_state' => 'ready'])->save();

    (new HandleCustomerRedactJob($store, ['customer' => ['id' => 1, 'phone' => '0611111111']]))->handle();

    expect(WhatsAppChat::withoutGlobalScopes()->count())->toBe(0)
        ->and($message->refresh()->body)->toBeNull()
        ->and($message->customer_phone)->toBe('');
    Storage::disk('local')->assertMissing('whatsapp/1/x.jpg');
});

test('unlinking a number removes its files', function () {
    $message = inboxReceives($this->account)->messages()->first();
    Storage::disk('local')->put('whatsapp/1/x.jpg', 'x');
    $message->forceFill(['media_path' => 'whatsapp/1/x.jpg'])->save();

    app(WhatsAppAccountService::class)->unlink($this->account);

    expect(WhatsAppChat::withoutGlobalScopes()->count())->toBe(0);
    Storage::disk('local')->assertMissing('whatsapp/1/x.jpg');
});

test('the messages already here become read chats', function () {
    $migration = require database_path('migrations/2027_01_03_000000_create_whatsapp_chats_table.php');
    $migration->down();

    foreach ([['+212600000000', 'out', 'Un'], ['212600000000', 'in', 'Deux'], ['0644444444', 'out', 'Trois']] as [$phone, $direction, $body]) {
        DB::table('whatsapp_messages')->insert([
            'business_id' => $this->admin->business_id, 'whatsapp_account_id' => $this->account->id, 'direction' => $direction,
            'customer_phone' => encrypt($phone, false), 'customer_phone_hash' => hash('sha256', $phone), 'body' => $body,
            'status' => 'sent', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $migration->up();

    $chat = WhatsAppChat::withoutGlobalScopes()->where('customer_phone_hash', WhatsAppOptoutService::hash('0600000000'))->firstOrFail();
    expect(WhatsAppChat::withoutGlobalScopes()->count())->toBe(2)
        ->and($chat->messages()->withoutGlobalScopes()->count())->toBe(2)
        ->and($chat->last_inbound_at)->not->toBeNull()
        ->and($chat->unread_count)->toBe(0);
});
