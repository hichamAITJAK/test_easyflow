<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use App\Services\Operations\WhatsApp\WhatsAppUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The WhatsApp section (PRD 13), one page per concern under a shared
 * sub-navigation: numbers, templates, automations, campaigns, usage.
 * Every page gets the linked account (the sub-nav and the empty states
 * depend on it); the rest is loaded only where it is shown.
 */
class WhatsAppController extends Controller
{
    public function __construct(
        private readonly WhatsAppAccountService $accounts,
        private readonly WhatsAppUsage $usage,
    ) {}

    public function numbers(Request $request): Response
    {
        $account = $this->account($request);

        return Inertia::render('whatsapp/numbers', [
            'account' => $this->accountPayload($account),
            'templates' => $account ? $this->templatesFor($account) : collect(),
            'automations' => $account ? $this->automationsFor($account) : collect(),
            'signup' => [
                'app_id' => config('services.whatsapp.app_id'),
                'config_id' => config('services.whatsapp.config_id'),
                'api_version' => config('services.whatsapp.api_version'),
                'webhook_url' => route('webhooks.whatsapp.receive'),
            ],
        ]);
    }

    public function templates(Request $request): Response
    {
        $account = $this->account($request);

        return Inertia::render('whatsapp/templates', [
            'account' => $this->accountPayload($account),
            'templates' => $account ? $this->templatesFor($account) : collect(),
            'usedTemplateIds' => $account ? $this->usedTemplateIds($account) : [],
            'variables' => WhatsAppTemplate::VARIABLES,
            'sample' => WhatsAppTemplateService::SAMPLE,
        ]);
    }

    public function automations(Request $request): Response
    {
        $account = $this->account($request);

        return Inertia::render('whatsapp/automations', [
            'account' => $this->accountPayload($account),
            'templates' => $account ? $this->templatesFor($account) : collect(),
            'automations' => $account ? $this->automationsFor($account) : collect(),
            'stores' => Store::where('business_id', $request->user()->business_id)->orderBy('name')->get(['id', 'name']),
            'triggers' => collect(WhatsAppAutomationTrigger::cases())->map(fn ($t): array => ['value' => $t->value, 'label' => $t->label()]),
        ]);
    }

    /** Phase 3 (PRD 13.7): the page exists so the section reads complete; the wizard comes later. */
    public function campaigns(Request $request): Response
    {
        return Inertia::render('whatsapp/campaigns', [
            'account' => $this->accountPayload($this->account($request)),
        ]);
    }

    public function usage(Request $request): Response
    {
        return Inertia::render('whatsapp/usage', [
            'account' => $this->accountPayload($this->account($request)),
            'usage' => $this->usage->monthly($request->user()->business_id),
        ]);
    }

    private function account(Request $request): ?WhatsAppAccount
    {
        $account = WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->orderByDesc('is_default')
            ->first();

        // Quality and tier change on Meta's side; a page load older than
        // an hour re-reads them.
        if ($account && ($account->last_synced_at === null || $account->last_synced_at->lt(now()->subHour()))) {
            $account = $this->accounts->refresh($account);
        }

        return $account;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function accountPayload(?WhatsAppAccount $account): ?array
    {
        if ($account === null) {
            return null;
        }

        $limit = $account->dailyConversationLimit();

        return [
            'id' => $account->id,
            'display_phone_number' => $account->display_phone_number,
            'verified_name' => $account->verified_name,
            'status' => $account->status,
            'quality_rating' => $account->quality_rating,
            'messaging_tier' => $account->messaging_tier,
            'daily_limit' => $limit === PHP_INT_MAX ? null : $limit,
            'auto_confirmation_enabled' => $account->auto_confirmation_enabled,
            'confirmation_template_id' => $account->confirmation_template_id,
            'thank_you_template_id' => $account->thank_you_template_id,
            'last_synced_at' => $account->last_synced_at?->toISOString(),
            'created_at' => $account->created_at?->toISOString(),
        ];
    }

    /**
     * @return Collection<int, WhatsAppTemplate>
     */
    private function templatesFor(WhatsAppAccount $account): Collection
    {
        return WhatsAppTemplate::where('whatsapp_account_id', $account->id)->orderBy('name')->get();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function automationsFor(WhatsAppAccount $account): Collection
    {
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = WhatsAppAutomation::where('whatsapp_account_id', $account->id)->orderBy('created_at')->get()
            ->map(fn (WhatsAppAutomation $a): array => [
                'id' => $a->id,
                'name' => $a->name,
                'trigger' => $a->trigger->value,
                'template_id' => $a->templateId(),
                'store_ids' => $a->storeIds(),
                'is_active' => $a->is_active,
                'sent_count' => $a->sent_count,
                'created_at' => $a->created_at?->toISOString(),
            ]);

        return $rows;
    }

    /**
     * @return array<int, int>
     */
    private function usedTemplateIds(WhatsAppAccount $account): array
    {
        $ids = WhatsAppAutomation::where('whatsapp_account_id', $account->id)->get()
            ->map(fn (WhatsAppAutomation $a): ?int => $a->templateId())
            ->push($account->confirmation_template_id, $account->thank_you_template_id)
            ->filter()
            ->unique()
            ->values();

        return $ids->map(fn ($id): int => (int) $id)->all();
    }
}
