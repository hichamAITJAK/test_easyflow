<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppCampaignStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateCategory;
use App\Enums\WhatsAppTemplateStatus;
use App\Http\Controllers\Concerns\BuildsTableQuery;
use App\Http\Controllers\Controller;
use App\Http\Controllers\WhatsApp\Concerns\ResolvesWhatsAppAccount;
use App\Http\Requests\WhatsApp\SaveCampaignRequest;
use App\Models\Customer;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppCampaignAudience;
use App\Services\Operations\WhatsApp\WhatsAppCampaignSender;
use App\Services\Operations\WhatsApp\WhatsAppCampaignStats;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Campaigns (PRD 13.7, UC-W5): the list, the three-step wizard, and what
 * became of each message.
 */
class WhatsAppCampaignController extends Controller
{
    use BuildsTableQuery, ResolvesWhatsAppAccount;

    public function __construct(
        private readonly WhatsAppCampaignAudience $audience,
        private readonly WhatsAppCampaignSender $sender,
        private readonly WhatsAppCampaignStats $stats,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->account($request);
        $campaigns = WhatsAppCampaign::where('whatsapp_account_id', $account->id ?? 0)
            ->with('template:id,name')
            ->latest('id')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();
        $funnels = $this->stats->funnels($campaigns->pluck('id')->all());

        return Inertia::render('whatsapp/campaigns', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'campaigns' => $campaigns->through(fn (WhatsAppCampaign $c): array => $this->payload($c, $funnels[$c->id])),
            'hasTemplate' => $account !== null && $this->templates($account)->isNotEmpty(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $account = $this->account($request);

        return $account ? $this->wizard($request, $account, null) : to_route('whatsapp.index');
    }

    public function edit(Request $request, WhatsAppCampaign $campaign): Response|RedirectResponse
    {
        $this->own($request, $campaign);

        return $campaign->status->isEditable()
            ? $this->wizard($request, $campaign->account()->firstOrFail(), $campaign)
            : to_route('whatsapp.campaigns.show', $campaign);
    }

    private function wizard(Request $request, WhatsAppAccount $account, ?WhatsAppCampaign $campaign): Response
    {
        $businessId = $request->user()->business_id;

        return Inertia::render('whatsapp/campaign-wizard', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'campaign' => $campaign ? [
                ...$this->payload($campaign, $this->stats->funnels([$campaign->id])[$campaign->id]),
                'variables' => (object) ($campaign->variables ?? []),
                'audience' => (object) ($campaign->audience ?? []),
                'scheduled_local' => $campaign->scheduled_at?->timezone((string) config('services.whatsapp.timezone'))->format('Y-m-d\TH:i'),
            ] : null,
            'templates' => $this->templates($account),
            'sample' => WhatsAppTemplateService::SAMPLE,
            'businessName' => $request->user()->business->name ?? '',
            'stores' => Store::where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'cities' => Customer::where('business_id', $businessId)
                ->whereNotNull('city')
                ->where('city', '!=', '')
                ->distinct()
                ->orderBy('city')
                ->limit(1000)
                ->pluck('city'),
            'capacity' => $this->sender->capacity($account),
        ]);
    }

    /**
     * The live recipient count, for the filters or the file as they are
     * now. Nothing is stored.
     */
    public function audience(Request $request): JsonResponse
    {
        $businessId = $request->user()->business_id;
        $request->validate(SaveCampaignRequest::audienceRules($businessId), [
            'file.mimes' => __('Upload a CSV file.'),
            'file.max' => __('The file is too large. The limit is 5 MB.'),
        ]);

        if ($request->input('audience_type') === WhatsAppCampaign::AUDIENCE_FILE) {
            $file = $request->file('file');

            if ($file === null) {
                throw ValidationException::withMessages(['file' => __('Upload a CSV file.')]);
            }

            return response()->json($this->audience->readFile($businessId, $file)['counts'] ?? throw $this->noPhoneColumn());
        }

        return response()->json($this->audience->countCustomers($businessId, SaveCampaignRequest::filters($request->input('audience'))));
    }

    public function store(SaveCampaignRequest $request): RedirectResponse
    {
        return $this->save($request, new WhatsAppCampaign([
            'business_id' => $request->user()->business_id,
            'created_by_user_id' => $request->user()->id,
        ]));
    }

    public function update(SaveCampaignRequest $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        $this->own($request, $campaign);

        return $this->save($request, $campaign);
    }

    private function save(SaveCampaignRequest $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        $launch = $request->launching();
        $fromFile = $request->input('audience_type') === WhatsAppCampaign::AUDIENCE_FILE;
        $file = $fromFile ? $request->file('file') : null;
        $people = $file ? $this->audience->readFile($campaign->business_id, $file) : null;

        if ($people !== null && $people['counts'] === null) {
            throw $this->noPhoneColumn();
        }

        $saved = DB::transaction(function () use ($request, $campaign, $launch, $fromFile, $people): bool {
            // Locked: the scheduler may be starting it at this very moment.
            if ($campaign->exists) {
                $current = WhatsAppCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();

                if (! $current->status->isEditable()) {
                    return false;
                }
            }

            $campaign->fill([
                'whatsapp_account_id' => $request->integer('whatsapp_account_id'),
                'template_id' => $request->input('template_id'),
                'name' => trim((string) $request->validated('name')),
                'variables' => array_map(fn (array $v): array => [
                    'source' => (string) $v['source'],
                    'text' => trim((string) ($v['text'] ?? '')),
                ], $request->validated('variables') ?? []),
                'audience_type' => $request->validated('audience_type'),
                'audience' => $fromFile ? null : SaveCampaignRequest::filters($request->input('audience')),
                'respect_quiet_hours' => $request->boolean('respect_quiet_hours'),
                'status' => $launch ? WhatsAppCampaignStatus::SCHEDULED : WhatsAppCampaignStatus::DRAFT,
                'scheduled_at' => $request->scheduledAt() ?? ($launch ? now() : null),
            ])->save();

            if ($people !== null) {
                $this->audience->store($campaign, $people['people']);
            } elseif (! $fromFile) {
                $this->audience->clear($campaign);
            }

            $campaign->update(['recipients_count' => $fromFile
                ? $campaign->recipients()->count()
                : $this->audience->countCustomers($campaign->business_id, $campaign->audience ?? [])['recipients']]);

            if ($launch && $campaign->recipients_count === 0) {
                throw ValidationException::withMessages(['audience' => __('This audience is empty. Widen the filters or upload a list.')]);
            }

            return true;
        });

        if (! $saved) {
            return $this->done($campaign, 'error', __('This campaign has already started.'));
        }

        if (! $launch) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft saved.')]);

            return to_route('whatsapp.campaigns.edit', $campaign);
        }

        if ($request->scheduledAt() === null) {
            $this->sender->start($campaign);

            return $this->done($campaign, 'success', __('Campaign started. The first messages leave within a minute.'));
        }

        return $this->done($campaign, 'success', __('Campaign scheduled.'));
    }

    public function show(Request $request, WhatsAppCampaign $campaign): Response
    {
        $this->own($request, $campaign);
        $account = $campaign->account()->firstOrFail();
        $view = in_array($request->query('view'), WhatsAppCampaignStats::VIEWS, true) ? (string) $request->query('view') : 'all';
        $campaign->load('template');

        return Inertia::render('whatsapp/campaign', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'campaign' => $this->payload($campaign, $this->stats->funnels([$campaign->id])[$campaign->id]),
            'template' => $campaign->template,
            'variables' => (object) ($campaign->variables ?? []),
            'clicks' => $this->stats->clicks($campaign),
            'holding' => $this->sender->holding($campaign, $account),
            'view' => $view,
            'recipients' => $this->stats->recipients($campaign, $view)
                ->paginate($this->resolvePerPage($request))
                ->withQueryString()
                ->through(fn (WhatsAppCampaignRecipient $r): array => $this->recipientPayload($r)),
        ]);
    }

    public function pause(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        return $this->move($request, $campaign, [WhatsAppCampaignStatus::SENDING], [
            'status' => WhatsAppCampaignStatus::PAUSED,
            'pause_reason' => WhatsAppCampaign::PAUSED_BY_USER,
        ], __('Campaign paused.'));
    }

    public function resume(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        return $this->move($request, $campaign, [WhatsAppCampaignStatus::PAUSED], [
            'status' => WhatsAppCampaignStatus::SENDING,
            'pause_reason' => null,
        ], __('Campaign resumed.'));
    }

    public function cancel(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        return $this->move($request, $campaign, [WhatsAppCampaignStatus::SCHEDULED, WhatsAppCampaignStatus::SENDING, WhatsAppCampaignStatus::PAUSED], [
            'status' => WhatsAppCampaignStatus::CANCELLED,
            'pause_reason' => null,
            'finished_at' => now(),
        ], __('Campaign cancelled.'));
    }

    /**
     * A new draft with the same message and audience.
     */
    public function duplicate(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        $this->own($request, $campaign);

        $copy = DB::transaction(function () use ($request, $campaign): WhatsAppCampaign {
            $copy = WhatsAppCampaign::create([
                ...$campaign->only(['business_id', 'whatsapp_account_id', 'template_id', 'variables', 'audience_type', 'audience', 'respect_quiet_hours', 'recipients_count']),
                'name' => mb_substr(__(':name (copy)', ['name' => $campaign->name]), 0, 120),
                'created_by_user_id' => $request->user()->id,
                'status' => WhatsAppCampaignStatus::DRAFT,
            ]);

            if ($campaign->audience_type === WhatsAppCampaign::AUDIENCE_FILE) {
                $copy->update(['recipients_count' => $this->audience->copy($campaign, $copy)]);
            }

            return $copy;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Copied as a draft.')]);

        return to_route('whatsapp.campaigns.edit', $copy);
    }

    /** Drafts only: a sent campaign is history. */
    public function destroy(Request $request, WhatsAppCampaign $campaign): RedirectResponse
    {
        $this->own($request, $campaign);
        abort_unless($campaign->status === WhatsAppCampaignStatus::DRAFT, 422);

        $campaign->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft deleted.')]);

        return to_route('whatsapp.campaigns.index', ['account' => $campaign->whatsapp_account_id]);
    }

    /**
     * Change status only if it still is what the user saw.
     *
     * @param  array<int, WhatsAppCampaignStatus>  $from
     * @param  array<string, mixed>  $to
     */
    private function move(Request $request, WhatsAppCampaign $campaign, array $from, array $to, string $message): RedirectResponse
    {
        $this->own($request, $campaign);

        $moved = WhatsAppCampaign::whereKey($campaign->id)->whereIn('status', $from)->update($to) === 1;

        Inertia::flash('toast', [
            'type' => $moved ? 'success' : 'error',
            'message' => $moved ? $message : __('This campaign has changed in the meantime.'),
        ]);

        return back();
    }

    private function done(WhatsAppCampaign $campaign, string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('whatsapp.campaigns.show', $campaign);
    }

    private function own(Request $request, WhatsAppCampaign $campaign): void
    {
        abort_unless($campaign->business_id === $request->user()->business_id, 403);
    }

    private function noPhoneColumn(): ValidationException
    {
        return ValidationException::withMessages(['file' => __('No phone column found. Name it "phone" or "téléphone" in the first row.')]);
    }

    /**
     * What a campaign may send: approved Marketing templates.
     *
     * @return Collection<int, WhatsAppTemplate>
     */
    private function templates(WhatsAppAccount $account): Collection
    {
        return WhatsAppTemplate::where('whatsapp_account_id', $account->id)
            ->where('category', WhatsAppTemplateCategory::MARKETING)
            ->where('status', WhatsAppTemplateStatus::APPROVED)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, int>  $funnel
     * @return array<string, mixed>
     */
    private function payload(WhatsAppCampaign $campaign, array $funnel): array
    {
        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'status' => $campaign->status->value,
            'pause_reason' => $campaign->pause_reason,
            'template_id' => $campaign->template_id,
            'template_name' => $campaign->template?->name,
            'audience_type' => $campaign->audience_type,
            'respect_quiet_hours' => $campaign->respect_quiet_hours,
            'recipients_count' => $campaign->recipients_count,
            'funnel' => $funnel,
            'scheduled_at' => $campaign->scheduled_at?->toISOString(),
            'started_at' => $campaign->started_at?->toISOString(),
            'finished_at' => $campaign->finished_at?->toISOString(),
            'created_at' => $campaign->created_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recipientPayload(WhatsAppCampaignRecipient $recipient): array
    {
        $message = $recipient->message;

        // Once Meta has it, the message knows more than we do.
        $status = $recipient->status === WhatsAppCampaignRecipient::SENT && $message !== null && $message->status !== WhatsAppMessageStatus::QUEUED
            ? $message->status->value
            : $recipient->status;

        return [
            'id' => $recipient->id,
            'name' => $recipient->name,
            'phone' => $recipient->phone,
            'status' => $status,
            'error' => $status === WhatsAppCampaignRecipient::FAILED ? $message?->error : null,
            'sent_at' => $message?->sent_at?->toISOString(),
            'clicked_button' => $recipient->clicked_button,
            'reply' => $recipient->reply?->body,
            'replied_at' => $recipient->replied_at?->toISOString(),
            'opted_out_at' => $recipient->opted_out_at?->toISOString(),
        ];
    }
}
