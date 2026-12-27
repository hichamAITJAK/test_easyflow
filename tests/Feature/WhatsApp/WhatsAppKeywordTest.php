<?php

use App\Enums\OrderConfirmationStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppMessage;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use App\Services\Operations\WhatsApp\WhatsAppKeywordMatcher;
use App\Services\Operations\WhatsApp\WhatsAppOptoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => fakeMetaOk());

const KW_PHONE = '212612345678';

function kwFlow(array $keywords, array $steps, string $match = 'contains'): array
{
    $flow = ['nodes' => [['id' => 't', 'type' => 'trigger', 'data' => ['trigger' => 'message_received', 'match' => $match, 'keywords' => $keywords]]], 'edges' => []];

    foreach ($steps as $i => [$type, $data]) {
        $previous = end($flow['nodes']);
        $flow['nodes'][] = ['id' => "s{$i}", 'type' => $type, 'data' => $data];
        $flow['edges'][] = ['id' => "e{$i}", 'source' => $previous['id'], 'target' => "s{$i}", 'sourceHandle' => $previous['type'] === 'condition' ? 'true' : null];
    }

    return $flow;
}

function kwReply(string $text, string $withoutOrder = ''): array
{
    return ['action', ['action' => 'send_text', 'text' => $text, 'text_without_order' => $withoutOrder]];
}

function kwAutomation(WhatsAppAccount $account, array $flow, array $overrides = []): WhatsAppAutomation
{
    return WhatsAppAutomation::withoutGlobalScopes()->create([
        'business_id' => $account->business_id,
        'whatsapp_account_id' => $account->id,
        'name' => 'Keywords',
        'trigger' => 'message_received',
        'flow' => $flow,
        'is_active' => true,
        ...$overrides,
    ]);
}

/** The customer writes, the webhook answers Meta, then the reply goes out. */
function kwWrite(WhatsAppAccount $account, string $text, array $extra = []): void
{
    app(WhatsAppInboundHandler::class)->handleMessage($account, [
        'id' => 'wamid.in.'.uniqid('', true), 'from' => KW_PHONE, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text], ...$extra,
    ]);
    app()->terminate();
    // One app serves the whole test: a real request ends here.
    (fn () => $this->terminatingCallbacks = [])->call(app());
}

function kwReplies(): array
{
    return WhatsAppMessage::withoutGlobalScopes()->where('direction', 'out')->orderBy('id')->pluck('body')->all();
}

function kwOrder(int $businessId, array $overrides = []): Order
{
    return makeOrder($businessId, [
        'customer_name' => 'Fatima Zahra',
        'customer_phone' => '0612345678',
        'customer_phone_hash' => WhatsAppOptoutService::hash('0612345678'),
        'confirmation_status' => 'assigned',
        ...$overrides,
    ]);
}

test('words are matched whole, whatever the accents, capitals or arabic spelling', function (string $text, string $keyword, string $mode, bool $expected) {
    expect((new WhatsAppKeywordMatcher)->matches($text, $keyword, $mode))->toBe($expected);
})->with([
    ['Salam, PRIX svp ?', 'prix', 'contains', true],
    ['une annonce', 'non', 'contains', false],
    ['Où est ma commande??', 'ou est ma commande', 'contains', true],
    ['bghit nbdel l’adresse', "l'adresse", 'contains', true],
    ['شحال الثمن ديالو', 'ثمن', 'contains', true],
    ['وبشحال هادا', 'بشحال', 'contains', true],
    ['أريد الطلبيّة', 'اريد', 'starts', true],
    ['prix ?', 'prix', 'exact', true],
    ['prix livraison', 'prix', 'exact', false],
    ['le prix', 'prix', 'starts', false],
    ['prixx', 'prix', 'contains', false],
    ['👍', 'prix', 'contains', false],
]);

test('a customer asking for their order gets its status', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    kwOrder($account->business_id, ['reference' => 'EF-1', 'ordered_at' => now()->subMonth()]);
    $order = kwOrder($account->business_id, ['reference' => 'EF-2', 'confirmation_status' => 'submitted_to_courier', 'delivery_status' => 'out_for_delivery', 'ordered_at' => now()]);
    $automation = kwAutomation($account, kwFlow(['fin wslat'], [kwReply('Bonjour {{customer_name}}, commande {{order_reference}} : {{delivery_status}}.')]));

    kwWrite($account, 'Salam fin wslat commande');

    expect(kwReplies())->toBe(['Bonjour Fatima, commande EF-2 : en cours de livraison.'])
        ->and($automation->fresh()->sent_count)->toBe(1)
        ->and(WhatsAppAutomationRun::withoutGlobalScopes()->sole()->only(['order_id', 'status']))->toBe(['order_id' => $order->id, 'status' => 'done']);
});

test('without an order the other text is sent, or nothing', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    kwAutomation($account, kwFlow(['suivi'], [kwReply('{{order_reference}}', 'Aucune commande.')]));
    kwAutomation($account, kwFlow(['total'], [kwReply('{{total}}')]));
    kwAutomation($account, kwFlow(['prix'], [kwReply('Bonjour {{customer_name}} , 199 DH')]));

    kwWrite($account, 'suivi');
    kwWrite($account, 'total');
    kwWrite($account, 'prix');

    expect(kwReplies())->toBe(['Aucune commande.', 'Bonjour, 199 DH'])
        ->and(WhatsAppAutomationRun::withoutGlobalScopes()->whereNull('order_id')->count())->toBe(3);
});

test('one automation answers, once an hour', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    kwAutomation($account, kwFlow(['prix'], [kwReply('large')]));
    kwAutomation($account, kwFlow(['prix livraison'], [kwReply('longer')]));
    kwAutomation($account, kwFlow(['prix livraison rabat'], [kwReply('exact')], 'exact'));
    kwAutomation($account, kwFlow(['prix'], [kwReply('off')], 'exact'), ['is_active' => false]);

    kwWrite($account, 'prix livraison rabat');
    kwWrite($account, 'prix livraison fes');
    kwWrite($account, 'prix livraison casa');
    expect(kwReplies())->toBe(['exact', 'longer']);

    $this->travel(61)->minutes();
    kwWrite($account, 'prix livraison casa');
    expect(kwReplies())->toBe(['exact', 'longer', 'longer']);
});

test('stop comes first, and those who said it get no automatic reply', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    kwAutomation($account, kwFlow(['promo', 'prix'], [kwReply('Réponse')]));

    kwWrite($account, 'stop promo');
    expect(kwReplies())->toHaveCount(1)->not->toContain('Réponse')
        ->and(WhatsAppAutomationRun::withoutGlobalScopes()->count())->toBe(0);

    kwWrite($account, 'prix');
    expect(kwReplies())->toHaveCount(1)
        ->and(WhatsAppAutomationRun::withoutGlobalScopes()->sole()->steps[1])->toMatchArray(['result' => 'skipped', 'detail' => 'opted_out']);
});

test('a word can hand the order to an agent and never changes its status', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    $order = kwOrder($account->business_id);
    // A row edited by hand still cannot confirm: no such step passes the canvas.
    kwAutomation($account, kwFlow(['adresse'], [['condition', ['groups' => [[['field' => 'confirmation_status', 'op' => 'in', 'value' => ['assigned']]]]]], ['action', ['action' => 'flag_agent']]]));

    kwWrite($account, 'oui');
    kwWrite($account, 'je change mon adresse');

    expect($order->fresh()->whatsapp_agent_requested)->toBeTrue()
        ->and($order->fresh()->confirmation_status)->toBe(OrderConfirmationStatus::ASSIGNED);
});

test('buttons, late messages and other numbers start nothing', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    $other = waAccount(makeBusinessUser()->business_id, ['phone_number_id' => '999']);
    kwAutomation($account, kwFlow(['prix'], [kwReply('Réponse')]));

    kwWrite($account, 'prix', ['timestamp' => (string) now()->subHours(25)->timestamp]);
    kwWrite($account, '', ['type' => 'button', 'button' => ['text' => 'prix', 'payload' => 'x']]);
    kwWrite($other, 'prix');

    expect(kwReplies())->toBe([]);
});

test('a reply that meta refuses is logged as failed', function () {
    $account = waAccount(makeBusinessUser()->business_id);
    $automation = kwAutomation($account, kwFlow(['prix'], [kwReply('Réponse')]));
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['message' => 'no']], 400)]);

    kwWrite($account, 'prix');

    expect($automation->fresh()->sent_count)->toBe(0)
        ->and(WhatsAppAutomationRun::withoutGlobalScopes()->sole()->steps[1]['result'])->toBe('failed');
});

test('the canvas saves keywords and refuses what they may not do', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $save = fn (array $flow) => $this->actingAs($user)->post(route('whatsapp.automations.flow.store'), [
        'whatsapp_account_id' => $account->id, 'name' => 'Prix', 'is_active' => true, 'flow' => $flow,
    ]);

    $save(kwFlow(['Prix', 'prix ', '  ', 'ch7al'], [kwReply('Voici {{store_name}}')]))->assertSessionHasNoErrors();
    expect(WhatsAppAutomation::withoutGlobalScopes()->sole()->flow['nodes'][0]['data']['keywords'])->toBe(['Prix', 'ch7al']);

    $save(kwFlow([], [kwReply('x')]))->assertSessionHasErrors('nodes.t');
    $save(kwFlow(['stop'], [kwReply('x')]))->assertSessionHasErrors('nodes.t');
    $save(kwFlow(['prix'], [kwReply('')]))->assertSessionHasErrors('nodes.s0');
    $save(kwFlow(['prix'], [kwReply('{{phone}}')]))->assertSessionHasErrors('nodes.s0');
    $save(kwFlow(['oui'], [['action', ['action' => 'set_status', 'status' => 'confirmed']]]))->assertSessionHasErrors('nodes.s0');
    $save(kwFlow(['prix'], [['delay', ['mode' => 'delay', 'amount' => 1, 'unit' => 'days']], kwReply('x')]))->assertSessionHasErrors('nodes.s0');

    $orderFlow = kwFlow(['x'], [kwReply('x')]);
    $orderFlow['nodes'][0]['data'] = ['trigger' => 'order_created'];
    $save($orderFlow)->assertSessionHasErrors('nodes.s0');

    $this->actingAs($user)->post(route('whatsapp.automations.store'), [
        'whatsapp_account_id' => $account->id, 'name' => 'x', 'trigger' => 'message_received', 'template_id' => waTemplate($account)->id,
    ])->assertSessionHasErrors('trigger');

    expect(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(1);
});
