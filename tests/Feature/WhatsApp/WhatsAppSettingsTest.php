<?php

use App\Enums\UserRole;
use App\Enums\WhatsAppAutomationTrigger;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('the whatsapp section is for managers only', function () {
    $this->actingAs(makeBusinessUser())
        ->get(route('whatsapp.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('whatsapp/numbers')
            ->where('account', null)
            ->has('accounts', 0));

    $this->actingAs(makeBusinessUser())->get(route('whatsapp.link'))->assertInertia(fn ($page) => $page
        ->component('whatsapp/link')
        ->has('signup'));

    $this->actingAs(makeBusinessUser(['role' => UserRole::CONFIRMATION_AGENT]))
        ->get(route('whatsapp.index'))
        ->assertForbidden();
});

test('linking a number stores the token, subscribes, registers and seeds templates', function () {
    Http::fake([
        'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'biz-token']),
        'graph.facebook.com/*/111/subscribed_apps' => Http::response(['success' => true]),
        'graph.facebook.com/*/222/register' => Http::response(['success' => true]),
        'graph.facebook.com/*/222?*' => Http::response([
            'display_phone_number' => '+212 600-000000',
            'verified_name' => 'Ma Boutique',
            'quality_rating' => 'GREEN',
            'messaging_limit_tier' => 'TIER_250',
        ]),
    ]);

    $user = makeBusinessUser();

    $this->actingAs($user)
        ->post(route('whatsapp.accounts.store'), ['code' => 'one-time', 'waba_id' => '111', 'phone_number_id' => '222'])
        ->assertRedirect(route('whatsapp.numbers.show', WhatsAppAccount::withoutGlobalScopes()->first()));

    $account = WhatsAppAccount::withoutGlobalScopes()->where('business_id', $user->business_id)->first();
    expect($account)->not->toBeNull()
        ->and($account->access_token)->toBe('biz-token')
        ->and($account->messaging_tier)->toBe('TIER_250')
        ->and($account->dailyConversationLimit())->toBe(250)
        ->and($account->templates()->withoutGlobalScopes()->count())->toBe(3)
        ->and($account->templates()->withoutGlobalScopes()->where('status', 'draft')->count())->toBe(3);

    expect($account->getAttributes()['access_token'])->not->toBe('biz-token');
});

test('a template is created as a draft, submitted to meta and edited back into review', function () {
    Http::fake([
        'graph.facebook.com/*/111/message_templates' => Http::response(['id' => 'tpl-9', 'status' => 'PENDING']),
        'graph.facebook.com/*/tpl-9' => Http::response(['success' => true]),
    ]);

    $user = makeBusinessUser();
    $account = waAccount($user->business_id);

    $this->actingAs($user)->post(route('whatsapp.templates.store'), [
        'name' => 'Rappel livraison',
        'language' => 'fr',
        'category' => 'utility',
        'body' => 'Bonjour {{customer_name}}, votre colis {{order_reference}} arrive.',
        'buttons' => [['text' => 'OK', 'payload' => 'ok']],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $template = WhatsAppTemplate::withoutGlobalScopes()->where('name', 'Rappel livraison')->first();
    expect($template->status)->toBe(WhatsAppTemplateStatus::DRAFT)
        ->and($template->bodyVariables())->toBe(['customer_name', 'order_reference']);

    $this->actingAs($user)->post(route('whatsapp.templates.submit', $template))->assertRedirect()->assertSessionHasNoErrors();

    $template->refresh();
    expect($template->status)->toBe(WhatsAppTemplateStatus::PENDING)->and($template->meta_template_id)->toBe('tpl-9');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/111/message_templates')
        && $request['name'] === 'rappel_livraison'
        && $request['components'][0]['text'] === 'Bonjour {{1}}, votre colis {{2}} arrive.'
        && $request['components'][0]['example']['body_text'][0] === ['Fatima', 'EF-10234']
        && $request['components'][1]['buttons'][0]['type'] === 'QUICK_REPLY');

    $template->update(['status' => WhatsAppTemplateStatus::APPROVED]);

    $this->actingAs($user)->patch(route('whatsapp.templates.update', $template), [
        'name' => 'Renamed is ignored',
        'language' => 'ar',
        'category' => 'utility',
        'body' => 'Nouveau texte {{customer_name}}.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $template->refresh();
    expect($template->status)->toBe(WhatsAppTemplateStatus::DRAFT)
        ->and($template->name)->toBe('Rappel livraison')
        ->and($template->language)->toBe('fr')
        ->and($template->body)->toBe('Nouveau texte {{customer_name}}.');
});

test('auto-confirmation settings and automations are saved for the own business only', function () {
    $user = makeBusinessUser();
    $other = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account);
    $store = makeStore($user->business_id);

    $this->actingAs($user)->patch(route('whatsapp.accounts.update', $account), [
        'auto_confirmation_enabled' => true,
        'confirmation_template_id' => $template->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($account->fresh()->auto_confirmation_enabled)->toBeTrue()
        ->and($account->fresh()->confirmation_template_id)->toBe($template->id);

    $this->actingAs($other)->patch(route('whatsapp.accounts.update', $account), ['auto_confirmation_enabled' => false])
        ->assertNotFound();

    $this->actingAs($user)->post(route('whatsapp.automations.store'), [
        'name' => 'Merci après livraison',
        'trigger' => 'delivered',
        'template_id' => $template->id,
        'store_ids' => [$store->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $automation = WhatsAppAutomation::withoutGlobalScopes()->first();
    expect($automation->trigger->value)->toBe('delivered')
        ->and($automation->templateIds())->toBe([$template->id])
        ->and($automation->flow['nodes'][1]['data']['groups'][0][0]['value'])->toBe([$store->id])
        ->and($automation->flow['nodes'])->toHaveCount(3);

    $this->actingAs($user)->post(route('whatsapp.automations.toggle', $automation))->assertRedirect();
    expect($automation->fresh()->is_active)->toBeFalse();

    $this->actingAs($other)->delete(route('whatsapp.automations.destroy', $automation))->assertNotFound();
    expect(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(1);
});

test('unlinking disables automations and removes the number', function () {
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);
    $template = waTemplate($account);
    WhatsAppAutomation::withoutGlobalScopes()->create([
        'business_id' => $user->business_id,
        'whatsapp_account_id' => $account->id,
        'name' => 'x',
        'trigger' => 'delivered',
        'flow' => WhatsAppAutomation::linearFlow(WhatsAppAutomationTrigger::DELIVERED, $template->id),
        'is_active' => true,
    ]);

    $this->actingAs($user)->delete(route('whatsapp.accounts.destroy', $account))->assertRedirect();

    expect(WhatsAppAccount::withoutGlobalScopes()->count())->toBe(0)
        ->and(WhatsAppTemplate::withoutGlobalScopes()->count())->toBe(0)
        ->and(WhatsAppAutomation::withoutGlobalScopes()->count())->toBe(0);
});

test('checking a template status reads it from meta', function () {
    Http::fake(['graph.facebook.com/*/tpl-1?*' => Http::response(['id' => 'tpl-1', 'status' => 'APPROVED'])]);

    $user = makeBusinessUser();
    $template = waTemplate(waAccount($user->business_id), ['status' => WhatsAppTemplateStatus::PENDING]);

    $this->actingAs($user)->post(route('whatsapp.templates.sync', $template))->assertRedirect();

    expect($template->fresh()->status)->toBe(WhatsAppTemplateStatus::APPROVED);
});

test('a second number is not default, stores move between numbers, and the default survives an unlink', function () {
    $user = makeBusinessUser();
    $first = waAccount($user->business_id, ['is_default' => true]);
    $second = waAccount($user->business_id, ['phone_number_id' => '333', 'is_default' => false]);
    $store = makeStore($user->business_id);

    $this->actingAs($user)->put(route('whatsapp.accounts.stores', $first), ['store_ids' => [$store->id]])->assertRedirect()->assertSessionHasNoErrors();
    expect($first->stores()->pluck('stores.id')->all())->toBe([$store->id]);

    $this->actingAs($user)->put(route('whatsapp.accounts.stores', $second), ['store_ids' => [$store->id]])->assertRedirect();
    expect($first->stores()->count())->toBe(0)->and($second->stores()->pluck('stores.id')->all())->toBe([$store->id]);

    $this->actingAs($user)->post(route('whatsapp.accounts.default', $second))->assertRedirect();
    expect($second->fresh()->is_default)->toBeTrue()->and($first->fresh()->is_default)->toBeFalse();

    $this->actingAs($user)->get(route('whatsapp.index'))->assertInertia(fn ($page) => $page->has('accounts', 2)->where('accounts.0.id', $second->id));
    $this->actingAs($user)->get(route('whatsapp.numbers.show', $second))->assertInertia(fn ($page) => $page->component('whatsapp/number')->where('storeIds', [$store->id]));
    $this->actingAs(makeBusinessUser())->get(route('whatsapp.numbers.show', $second))->assertNotFound();

    $this->actingAs($user)->delete(route('whatsapp.accounts.destroy', $second))->assertRedirect();
    expect($first->fresh()->is_default)->toBeTrue()
        ->and(DB::table('store_whatsapp_account')->count())->toBe(0);
});

test('linking the default number again keeps it the default', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+212 600-000000'])]);
    $user = makeBusinessUser();
    $default = waAccount($user->business_id, ['is_default' => true, 'status' => 'token_invalid']);
    waAccount($user->business_id, ['phone_number_id' => '333', 'is_default' => false]);

    $this->actingAs($user)->post(route('whatsapp.accounts.store'), ['access_token' => 'new', 'waba_id' => '111', 'phone_number_id' => '222'])->assertSessionHasNoErrors();

    expect($default->refresh()->only(['is_default', 'status', 'access_token']))->toBe(['is_default' => true, 'status' => 'active', 'access_token' => 'new'])
        ->and(WhatsAppAccount::where('is_default', true)->count())->toBe(1);
});

test('replacing a token revives the number and leaves its setup alone', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['quality_rating' => 'GREEN'])]);
    $user = makeBusinessUser();
    $account = waAccount($user->business_id, ['is_default' => true, 'status' => 'token_invalid']);
    waTemplate($account);

    $this->actingAs($user)->post(route('whatsapp.accounts.token', $account), ['access_token' => 'new'])->assertSessionHasNoErrors();

    expect($account->refresh()->only(['status', 'access_token', 'is_default']))->toBe(['status' => 'active', 'access_token' => 'new', 'is_default' => true])
        ->and($account->templates()->count())->toBe(1);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/111/subscribed_apps') && $r->hasHeader('Authorization', 'Bearer new'));
});

test('a token Meta refuses is not kept, and another business cannot replace one', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Malformed access token bad']], 401)]);
    $user = makeBusinessUser();
    $account = waAccount($user->business_id);

    $this->actingAs($user)->post(route('whatsapp.accounts.token', $account), ['access_token' => 'bad'])->assertSessionHasErrors('access_token');
    expect($account->refresh()->only(['access_token', 'status']))->toBe(['access_token' => 'token', 'status' => 'active']);

    $status = $this->actingAs(makeBusinessUser())->post(route('whatsapp.accounts.token', $account), ['access_token' => 'x'])->status();
    expect($status)->toBeIn([403, 404]);
});
