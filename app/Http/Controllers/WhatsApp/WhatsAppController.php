<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\OrderSource;
use App\Enums\UserRole;
use App\Enums\WhatsAppAutomationTrigger;
use App\Enums\WhatsAppCampaignStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\WhatsApp\Concerns\ResolvesWhatsAppAccount;
use App\Models\Business;
use App\Models\EcommercePlatform;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Models\WhatsAppAutomationRun;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use App\Services\Operations\WhatsApp\WhatsAppButtonActions;
use App\Services\Operations\WhatsApp\WhatsAppCampaignSender;
use App\Services\Operations\WhatsApp\WhatsAppRecipes;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use App\Services\Operations\WhatsApp\WhatsAppUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The WhatsApp section (PRD 13), one page per concern under a shared
 * sub-navigation: numbers, templates, automations, campaigns, usage.
 * Every page gets the linked account (the sub-nav and the empty states
 * depend on it); the rest is loaded only where it is shown.
 */
class WhatsAppController extends Controller
{
    use ResolvesWhatsAppAccount;

    public function __construct(
        private readonly WhatsAppAccountService $accounts,
        private readonly WhatsAppUsage $usage,
        private readonly WhatsAppRecipes $recipes,
        private readonly WhatsAppCampaignSender $sender,
    ) {}

    /**
     * The linked numbers: how each one is doing, what needs a look, and
     * which one every store sends from.
     */
    public function numbers(Request $request): Response
    {
        $businessId = $request->user()->business_id;
        $accounts = $this->accounts($request);
        $templates = WhatsAppTemplate::where('business_id', $businessId)->orderBy('name')->get()->groupBy('whatsapp_account_id');
        $automations = WhatsAppAutomation::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'whatsapp_account_id'])
            ->groupBy('whatsapp_account_id');

        return Inertia::render('whatsapp/numbers', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $accounts->map(fn (WhatsAppAccount $a): array => [
                ...$this->accountPayload($a) ?? [],
                'stores' => $a->stores->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->values(),
                'reached_today' => $this->sender->reachedToday($a),
                'templates' => $templates->get($a->id, collect())->countBy(fn (WhatsAppTemplate $tpl): string => $tpl->status->value),
                // To send a test message.
                'approved_templates' => $templates->get($a->id, collect())->filter->isApproved()->values(),
                'automations' => $automations->get($a->id, collect())->pluck('name'),
            ]),
            'stores' => Store::where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'sample' => WhatsAppTemplateService::SAMPLE,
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
     * Manage one number: what it sends, how much arrives and what it
     * costs, its templates, automations and settings. Scoped by the global business scope on the binding.
     */
    public function show(Request $request, WhatsAppAccount $account): Response
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        if ($account->last_synced_at === null || $account->last_synced_at->lt(now()->subHour())) {
            $account = $this->accounts->refresh($account);
        }

        $account->load('stores:id,name');
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(WhatsAppUsage::NUMBER_PERIODS)],
            'automation' => ['nullable', 'integer'],
        ]);
        $period = $filters['period'] ?? '7d';
        $automation = isset($filters['automation']) ? (int) $filters['automation'] : null;

        return Inertia::render('whatsapp/number', [
            'filters' => ['period' => $period, 'automation' => $automation],
            'stats' => fn () => $this->usage->number($account, $period, $automation),
            'reachedToday' => fn () => $this->sender->reachedToday($account),
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'storeIds' => $account->stores->pluck('id')->all(),
            'templates' => fn () => $this->templatesFor($account),
            'usedBy' => fn () => (object) $this->templateUses($account),
            'variables' => WhatsAppTemplate::VARIABLES,
            'sample' => WhatsAppTemplateService::SAMPLE,
            'automations' => fn () => $this->automationsFor($account),
            ...$this->flowOptions($account->business_id),
            'webhookUrl' => route('webhooks.whatsapp.receive'),
        ]);
    }

    /**
     * @return array{app_id: mixed, config_id: mixed, api_version: mixed, utility_cost: float}
     */
    private function signup(): array
    {
        return [
            'app_id' => config('services.whatsapp.app_id'),
            'config_id' => config('services.whatsapp.config_id'),
            'api_version' => config('services.whatsapp.api_version'),
            'utility_cost' => $this->usage->rate('utility'),
        ];
    }

    public function templates(Request $request): Response
    {
        $account = $this->account($request);

        return Inertia::render('whatsapp/templates', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'templates' => $account ? $this->templatesFor($account) : collect(),
            'usedBy' => (object) ($account ? $this->templateUses($account) : []),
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

    /**
     * The ready-made automations, to pick one and adjust it.
     */
    public function automationTemplates(Request $request): Response|RedirectResponse
    {
        $account = $this->account($request);

        return $account ? Inertia::render('whatsapp/automation-templates', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'templates' => $this->templatesFor($account),
            'recipes' => $this->recipes->for($account),
            'installed' => (object) WhatsAppAutomation::where('whatsapp_account_id', $account->id)->whereNotNull('recipe')->pluck('id', 'recipe')->all(),
        ]) : to_route('whatsapp.index');
    }

    public function createAutomation(Request $request): Response|RedirectResponse
    {
        $account = $this->account($request);

        if ($account === null) {
            return to_route('whatsapp.index');
        }

        return $this->builder($account, null, collect($this->recipes->for($account))->firstWhere('key', $request->string('recipe')->toString()));
    }

    public function editAutomation(Request $request, WhatsAppAutomation $automation): Response
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        return $this->builder($automation->account()->firstOrFail(), $automation);
    }

    /**
     * The canvas (PRD 13.6), with everything its steps can pick from.
     *
     * @param  array<string, mixed>|null  $recipe  the ready-made one to start from
     */
    private function builder(WhatsAppAccount $account, ?WhatsAppAutomation $automation, ?array $recipe = null): Response
    {
        return Inertia::render('whatsapp/automation-builder', [
            'account' => $this->accountPayload($account),
            'automation' => $automation ? $this->automationPayload($automation) : null,
            'templates' => $this->templatesFor($account),
            'recipe' => $recipe,
            'sample' => [
                ...WhatsAppTemplateService::SAMPLE,
                'delivery_status' => 'en cours de livraison',
                'tracking' => 'Numéro de suivi : OZ123456789',
                'shop_link' => WhatsAppButtonActions::shopUrl($account, null) ?? '',
                'opening_time' => $account->quiet_end ?? '09:00',
            ],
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

    /**
     * What was sent, what it did and what Meta will charge for it.
     */
    public function usage(Request $request): Response
    {
        $filters = $this->usageFilters($request);
        $businessId = $request->user()->business_id;

        return Inertia::render('whatsapp/usage', [
            'account' => $this->accountPayload($this->account($request)),
            'accounts' => $this->switcher($request),
            'stores' => Store::where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'filters' => $filters,
            'usage' => fn () => $this->usage->overview($businessId, $filters['period'], $filters['number'], $filters['store']),
            'budget' => fn () => $this->usage->budget(Business::findOrFail($businessId)),
            'rates' => $this->usage->rates(),
        ]);
    }

    public function exportUsage(Request $request): StreamedResponse
    {
        $filters = $this->usageFilters($request);
        $lines = $this->usage->export($request->user()->business_id, $filters['period'], $filters['number'], $filters['store']);

        return response()->streamDownload(function () use ($lines): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            // Without a BOM, Excel mangles accents.
            fwrite($handle, "\u{FEFF}");

            foreach ($lines as $line) {
                fputcsv($handle, $line);
            }

            fclose($handle);
        }, 'whatsapp-usage-'.$filters['period'].'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The monthly amount to stay under; empty removes it. It warns, it
     * never stops a message.
     */
    public function updateBudget(Request $request): RedirectResponse
    {
        $data = $request->validate(['budget' => ['present', 'nullable', 'numeric', 'min:1', 'max:1000000']]);

        Business::findOrFail($request->user()->business_id)->update(['whatsapp_monthly_budget' => $data['budget']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['budget'] === null ? __('Budget removed.') : __('Budget saved.')]);

        return back();
    }

    /**
     * @return array{period: string, number: int|null, store: int|null}
     */
    private function usageFilters(Request $request): array
    {
        $businessId = $request->user()->business_id;
        $data = $request->validate([
            'period' => ['nullable', Rule::in([...WhatsAppUsage::PERIODS, ...WhatsAppUsage::NUMBER_PERIODS])],
            'number' => ['nullable', 'integer', Rule::exists('whatsapp_accounts', 'id')->where('business_id', $businessId)],
            'store' => ['nullable', 'integer', Rule::exists('stores', 'id')->where('business_id', $businessId)],
        ]);

        return [
            'period' => $data['period'] ?? '30d',
            'number' => isset($data['number']) ? (int) $data['number'] : null,
            'store' => isset($data['store']) ? (int) $data['store'] : null,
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
        $automations = WhatsAppAutomation::where('whatsapp_account_id', $account->id)->orderByDesc('is_active')->orderBy('created_at')->orderBy('id')->get();
        $stats = $this->runStats($automations->modelKeys());
        $messages = $this->usage->byAutomation($account->business_id, $automations->modelKeys());
        $lastRuns = WhatsAppAutomationRun::whereIn('automation_id', $automations->modelKeys())
            ->groupBy('automation_id')
            ->toBase()
            ->selectRaw('automation_id, max(id) as last_id');
        $lastRuns = WhatsAppAutomationRun::joinSub($lastRuns, 'latest', 'latest.last_id', '=', 'whatsapp_automation_runs.id')
            ->pluck('whatsapp_automation_runs.created_at', 'whatsapp_automation_runs.automation_id');
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $automations->map(fn (WhatsAppAutomation $a): array => [
            ...$this->automationPayload($a),
            'stats' => [
                ...$stats[$a->id] ?? ['runs' => 0, 'finished' => 0, 'failed' => 0],
                ...$messages[$a->id] ?? ['sent' => 0, 'read_rate' => null],
                'last_run_at' => isset($lastRuns[$a->id]) ? Carbon::parse($lastRuns[$a->id])->toISOString() : null,
            ],
        ]);

        return $rows;
    }

    /**
     * The last 30 days of each automation. A run whose message Meta refused
     * finishes all the same, so failures are read from the steps too.
     *
     * @param  array<int, int>  $automationIds
     * @return array<int, array{runs: int, finished: int, failed: int}>
     */
    private function runStats(array $automationIds): array
    {
        // MySQL prints its JSON with a space after the colon, SQLite without.
        $failed = "(status = 'failed' or steps like '%\"result\": \"failed\"%' or steps like '%\"result\":\"failed\"%')";

        return WhatsAppAutomationRun::whereIn('automation_id', $automationIds)
            ->where('created_at', '>', now()->subDays(30))
            ->groupBy('automation_id')
            ->toBase()
            ->selectRaw("automation_id, count(*) as runs, sum(case when status in ('done', 'failed') then 1 else 0 end) as finished, sum(case when status in ('done', 'failed') and {$failed} then 1 else 0 end) as failed")
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->automation_id => [
                'runs' => (int) $row->runs,
                'finished' => (int) $row->finished,
                'failed' => (int) $row->failed,
            ]])
            ->all();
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
     * What sends each template, by name: automations, switched on or not,
     * the auto-confirmation, and campaigns still to finish.
     *
     * @return array<int, list<string>>
     */
    private function templateUses(WhatsAppAccount $account): array
    {
        $uses = [];

        if ($account->confirmation_template_id) {
            $uses[$account->confirmation_template_id][] = __('Auto-confirmation');
        }

        if ($account->thank_you_template_id) {
            $uses[$account->thank_you_template_id][] = __('Thank-you message');
        }

        foreach (WhatsAppAutomation::where('whatsapp_account_id', $account->id)->orderByDesc('is_active')->orderBy('id')->get() as $automation) {
            foreach (array_unique($automation->templateIds()) as $id) {
                $uses[$id][] = $automation->name;
            }
        }

        $campaigns = WhatsAppCampaign::where('whatsapp_account_id', $account->id)
            ->whereNotNull('template_id')
            ->whereNotIn('status', [WhatsAppCampaignStatus::DONE, WhatsAppCampaignStatus::CANCELLED])
            ->get(['id', 'name', 'template_id']);

        foreach ($campaigns as $campaign) {
            $uses[(int) $campaign->template_id][] = $campaign->name;
        }

        return $uses;
    }
}
