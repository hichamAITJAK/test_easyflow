<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\OrderSource;
use App\Enums\UserRole;
use App\Enums\WhatsAppAutomationTrigger;
use App\Http\Controllers\Controller;
use App\Models\EcommercePlatform;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use App\Services\Operations\WhatsApp\WhatsAppUsage;
use Illuminate\Http\RedirectResponse;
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

    /**
     * The list of linked numbers. Each row carries just enough to compare
     * them; the manage page holds the rest.
     */
    public function numbers(Request $request): Response
    {
        $accounts = $this->accounts($request);
        $templateCounts = WhatsAppTemplate::where('business_id', $request->user()->business_id)
            ->toBase()
            ->selectRaw('whatsapp_account_id, sum(case when status = ? then 1 else 0 end) as approved, count(*) as total', ['approved'])
            ->groupBy('whatsapp_account_id')
            ->get()
            ->keyBy('whatsapp_account_id');
        $automationCounts = WhatsAppAutomation::where('business_id', $request->user()->business_id)
            ->where('is_active', true)
            ->toBase()
            ->selectRaw('whatsapp_account_id, count(*) as aggregate')
            ->groupBy('whatsapp_account_id')
            ->pluck('aggregate', 'whatsapp_account_id');

        return Inertia::render('whatsapp/numbers', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $accounts->map(fn (WhatsAppAccount $a): array => [
                ...$this->accountPayload($a) ?? [],
                'stores' => $a->stores->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->values(),
                'templates_approved' => (int) ($templateCounts[$a->id]->approved ?? 0),
                'templates_total' => (int) ($templateCounts[$a->id]->total ?? 0),
                'automations_active' => (int) ($automationCounts[$a->id] ?? 0),
            ]),
        ]);
    }

    /**
     * Link a (new) number: Embedded Signup or a pasted token.
     */
    public function link(Request $request): Response
    {
        return Inertia::render('whatsapp/link', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $this->switcher($request),
            'signup' => $this->signup(),
        ]);
    }

    /**
     * Manage one number: health, stores, auto-confirmation, and what it
     * sends. Scoped by the global business scope on the binding.
     */
    public function show(Request $request, WhatsAppAccount $account): Response
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        if ($account->last_synced_at === null || $account->last_synced_at->lt(now()->subHour())) {
            $account = $this->accounts->refresh($account);
        }

        $account->load('stores:id,name');

        return Inertia::render('whatsapp/number', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'storeIds' => $account->stores->pluck('id')->all(),
            'stores' => Store::where('business_id', $request->user()->business_id)->orderBy('name')->get(['id', 'name']),
            'templates' => $this->templatesFor($account),
            'automations' => $this->automationsFor($account),
            'signup' => $this->signup(),
        ]);
    }

    /**
     * @return array{app_id: mixed, config_id: mixed, api_version: mixed, webhook_url: string}
     */
    private function signup(): array
    {
        return [
            'app_id' => config('services.whatsapp.app_id'),
            'config_id' => config('services.whatsapp.config_id'),
            'api_version' => config('services.whatsapp.api_version'),
            'webhook_url' => route('webhooks.whatsapp.receive'),
        ];
    }

    public function templates(Request $request): Response
    {
        $account = $this->account($request);

        return Inertia::render('whatsapp/templates', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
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
            'accounts' => $this->switcher($request),
            'templates' => $account ? $this->templatesFor($account) : collect(),
            'automations' => $account ? $this->automationsFor($account) : collect(),
            ...$this->flowOptions($request->user()->business_id),
        ]);
    }

    public function createAutomation(Request $request): Response|RedirectResponse
    {
        $account = $this->account($request);

        return $account ? $this->builder($account, null) : to_route('whatsapp.index');
    }

    public function editAutomation(Request $request, WhatsAppAutomation $automation): Response
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        return $this->builder($automation->account()->firstOrFail(), $automation);
    }

    /**
     * The canvas (PRD 13.6), with everything its steps can pick from.
     */
    private function builder(WhatsAppAccount $account, ?WhatsAppAutomation $automation): Response
    {
        return Inertia::render('whatsapp/automation-builder', [
            'account' => $this->accountPayload($account),
            'automation' => $automation ? $this->automationPayload($automation) : null,
            'templates' => $this->templatesFor($account),
            'sample' => WhatsAppTemplateService::SAMPLE,
            ...$this->flowOptions($account->business_id),
            'runs' => fn () => $automation ? $this->runsFor($automation) : [],
        ]);
    }

    /**
     * The latest traversals, for the activity panel.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function runsFor(WhatsAppAutomation $automation): Collection
    {
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = WhatsAppAutomationRun::where('automation_id', $automation->id)
            ->with('order:id,reference')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (WhatsAppAutomationRun $run): array => [
                'id' => $run->id,
                'order_id' => $run->order_id,
                'order_reference' => $run->order?->reference,
                'status' => $run->status,
                'steps' => $run->steps,
                'created_at' => $run->created_at?->toISOString(),
            ]);

        return $rows;
    }

    /**
     * What flow steps refer to: the pickers' options, and the names the
     * flows are worded with.
     *
     * @return array<string, mixed>
     */
    private function flowOptions(int $businessId): array
    {
        return [
            'stores' => Store::where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'agents' => User::where('business_id', $businessId)
                ->where('role', UserRole::CONFIRMATION_AGENT)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name]),
            'sources' => EcommercePlatform::orderBy('name')->get(['slug', 'name'])
                ->map(fn (EcommercePlatform $p): array => ['value' => $p->slug, 'label' => $p->name])
                ->concat(array_map(fn (OrderSource $s): array => ['value' => $s->value, 'label' => $s->label()], OrderSource::cases()))
                ->unique('value')
                ->values(),
            'triggers' => $this->triggers(),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string, category: string}>
     */
    private function triggers(): array
    {
        return array_map(fn (WhatsAppAutomationTrigger $t): array => [
            'value' => $t->value,
            'label' => $t->label(),
            'category' => $t->category(),
        ], WhatsAppAutomationTrigger::cases());
    }

    /** Phase 3 (PRD 13.7): the page exists so the section reads complete; the wizard comes later. */
    public function campaigns(Request $request): Response
    {
        return Inertia::render('whatsapp/campaigns', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $this->switcher($request),
        ]);
    }

    public function usage(Request $request): Response
    {
        return Inertia::render('whatsapp/usage', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $this->switcher($request),
            'usage' => $this->usage->monthly($request->user()->business_id),
        ]);
    }

    /**
     * Every linked number, default first, with its store assignments.
     *
     * @return Collection<int, WhatsAppAccount>
     */
    private function accounts(Request $request): Collection
    {
        return WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->with('stores:id,name')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    /**
     * The number the templates and automations pages work on: the one in
     * `?account=`, else the default. Every page lists the others so the
     * user can switch.
     */
    private function account(Request $request): ?WhatsAppAccount
    {
        $query = WhatsAppAccount::where('business_id', $request->user()->business_id);

        $account = ($request->integer('account') ? (clone $query)->whereKey($request->integer('account'))->first() : null)
            ?? $query->orderByDesc('is_default')->orderBy('id')->first();

        // Quality and tier change on Meta's side; a page load older than
        // an hour re-reads them.
        if ($account && ($account->last_synced_at === null || $account->last_synced_at->lt(now()->subHour()))) {
            $account = $this->accounts->refresh($account);
        }

        return $account;
    }

    /**
     * The numbers the layout's switcher offers.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function switcher(Request $request): Collection
    {
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $this->accounts($request)->map(fn (WhatsAppAccount $a): array => [
            'id' => $a->id,
            'display_phone_number' => $a->display_phone_number,
            'verified_name' => $a->verified_name,
            'is_default' => $a->is_default,
        ]);

        return $rows;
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
            'is_default' => $account->is_default,
            'status' => $account->status,
            'quality_rating' => $account->quality_rating,
            'messaging_tier' => $account->messaging_tier,
            'daily_limit' => $limit === PHP_INT_MAX ? null : $limit,
            'auto_confirmation_enabled' => $account->auto_confirmation_enabled,
            'confirmation_template_id' => $account->confirmation_template_id,
            'thank_you_template_id' => $account->thank_you_template_id,
            'quiet_start' => $account->quiet_start,
            'quiet_end' => $account->quiet_end,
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
            ->map(fn (WhatsAppAutomation $a): array => $this->automationPayload($a));

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function automationPayload(WhatsAppAutomation $automation): array
    {
        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'trigger' => $automation->trigger->value,
            'flow' => $automation->flow,
            'is_active' => $automation->is_active,
            'sent_count' => $automation->sent_count,
            'created_at' => $automation->created_at?->toISOString(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function usedTemplateIds(WhatsAppAccount $account): array
    {
        $ids = WhatsAppAutomation::where('whatsapp_account_id', $account->id)->get()
            ->flatMap(fn (WhatsAppAutomation $a): array => $a->templateIds())
            ->push($account->confirmation_template_id, $account->thank_you_template_id)
            ->filter()
            ->unique()
            ->values();

        return $ids->map(fn ($id): int => (int) $id)->all();
    }
}
