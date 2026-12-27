<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppTemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\StoreTemplateRequest;
use App\Jobs\WhatsApp\SubmitWhatsAppTemplateJob;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class WhatsAppTemplateController extends Controller
{
    public function __construct(private readonly WhatsAppTemplateService $templates) {}

    public function store(StoreTemplateRequest $request): RedirectResponse
    {
        $account = $this->account($request);
        $data = $request->validated();

        $this->assertUniqueName($account, $data['name'], $data['language']);

        $template = WhatsAppTemplate::create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'status' => WhatsAppTemplateStatus::DRAFT,
            ...$this->attributes($data),
        ]);

        if ($request->boolean('submit')) {
            $this->submit($template);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Template saved as draft.')]);
        }

        return back();
    }

    public function update(StoreTemplateRequest $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);

        $data = $request->validated();

        // Meta names are permanent: a template already at Meta keeps its
        // name and language, only the content changes (and re-enters review).
        if ($template->meta_template_id) {
            $data['name'] = $template->name;
            $data['language'] = $template->language;
        } else {
            $this->assertUniqueName($template->account()->withoutGlobalScopes()->firstOrFail(), $data['name'], $data['language'], $template->id);
        }

        $template->fill($this->attributes($data));

        // Editing an approved template re-enters review (PRD 13.4): until
        // it is submitted again, it is a draft and nothing sends it.
        if ($template->isDirty(['body', 'header_type', 'header_text', 'footer', 'buttons', 'category']) && $template->status !== WhatsAppTemplateStatus::DRAFT) {
            $template->status = WhatsAppTemplateStatus::DRAFT;
            $template->rejection_reason = null;
            $template->paused_at = null;
        }

        $template->save();

        if ($request->boolean('submit')) {
            $this->submit($template);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Template saved.')]);
        }

        return back();
    }

    public function submit(WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === request()->user()->business_id, 403);

        try {
            $this->templates->submit($template);
        } catch (RequestException $e) {
            $detail = $e->response->json('error.error_user_msg') ?? $e->response->json('error.message') ?? (string) $e->response->status();

            throw ValidationException::withMessages(['submit' => __('Meta refused the template: :detail', ['detail' => $detail])]);
        } catch (Throwable $e) {
            Log::error("WhatsApp template #{$template->id} submit failed: ".get_class($e));

            throw ValidationException::withMessages(['submit' => __('Meta could not be reached. Try again in a moment.')]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $template->isApproved() ? __('Template approved by Meta.') : __('Template submitted to Meta for review.'),
        ]);

        return back();
    }

    /**
     * Every draft of a number to Meta, one queued job each.
     */
    public function submitAll(Request $request): RedirectResponse
    {
        $drafts = WhatsAppTemplate::where('whatsapp_account_id', $this->account($request)->id)
            ->where('status', WhatsAppTemplateStatus::DRAFT)
            ->pluck('id')
            ->each(fn (int $id) => SubmitWhatsAppTemplateJob::dispatch($id));

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':count templates are on their way to Meta. Refresh in a minute.', ['count' => $drafts->count()])]);

        return back();
    }

    public function duplicate(Request $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);

        $copy = $this->templates->duplicate($template);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Copied as a draft: :name.', ['name' => $copy->name])]);

        return back();
    }

    /**
     * Stop sending an approved template without losing Meta's approval.
     */
    public function pause(Request $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);
        abort_unless($template->isApproved(), 422);

        $template->update(['status' => WhatsAppTemplateStatus::PAUSED, 'paused_at' => now()]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template paused. Nothing sends it until you resume it.')]);

        return back();
    }

    /**
     * Only a pause set here: Meta lifts its own.
     */
    public function resume(Request $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);
        abort_unless($template->status === WhatsAppTemplateStatus::PAUSED && $template->paused_at !== null, 422);

        $template->update(['status' => WhatsAppTemplateStatus::APPROVED, 'paused_at' => null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template active again.')]);

        return back();
    }

    /**
     * Re-read the review status from Meta, for when the webhook was missed.
     */
    public function sync(Request $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);

        if ($template->status === WhatsAppTemplateStatus::DRAFT && ! $template->meta_template_id) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This template has not been submitted yet.')]);

            return back();
        }

        $before = $template->status;

        try {
            $this->templates->syncStatus($template);
        } catch (Throwable $e) {
            Log::warning("WhatsApp template #{$template->id} status check failed: ".get_class($e));
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Meta could not be reached. Try again in a moment.')]);

            return back();
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $template->status === $before
                ? __('Still :status at Meta.', ['status' => __(ucfirst(str_replace('pending', 'in review', $template->status->value)))])
                : __('Status updated: :status.', ['status' => __(ucfirst(str_replace('pending', 'in review', $template->status->value)))]),
        ]);

        return back();
    }

    /**
     * Bring in the templates already approved at Meta, its ready-made
     * `hello_world` included.
     */
    public function import(Request $request): RedirectResponse
    {
        $account = $this->account($request);

        try {
            $result = $this->templates->importApproved($account);
        } catch (Throwable $e) {
            Log::warning("WhatsApp template import failed for account #{$account->id}: ".get_class($e));

            $tokenRefused = $e instanceof RequestException && ($e->response->status() === 401 || $e->response->json('error.code') === 190);
            Inertia::flash('toast', ['type' => 'error', 'message' => $tokenRefused
                ? __("Meta refused this number's token. Replace it on the number's page, then import again.")
                : __('Meta could not be reached. Try again in a moment.')]);

            return back();
        }

        $message = match ($result['imported']) {
            0 => __('No new template to import.'),
            1 => __('1 template imported.'),
            default => __(':count templates imported.', ['count' => $result['imported']]),
        };

        if ($result['skipped'] !== []) {
            $names = implode(', ', array_slice($result['skipped'], 0, 3)).(count($result['skipped']) > 3 ? '…' : '');
            $message .= ' '.__('Left out: :names. Templates with variables, media or link buttons cannot be imported.', ['names' => $names]);
        }

        Inertia::flash('toast', ['type' => $result['imported'] > 0 ? 'success' : 'info', 'message' => $message]);

        return back();
    }

    public function destroy(Request $request, WhatsAppTemplate $template): RedirectResponse
    {
        abort_unless($template->business_id === $request->user()->business_id, 403);

        if ($template->meta_template_id) {
            try {
                $account = $template->account()->withoutGlobalScopes()->firstOrFail();
                WhatsAppCloudClient::forToken($account->access_token)->deleteTemplate($account->waba_id, WhatsAppTemplateService::metaName($template->name));
            } catch (Throwable $e) {
                // Already gone at Meta, or unreachable: the local row goes anyway.
                Log::info("WhatsApp template #{$template->id} delete at Meta skipped: ".get_class($e));
            }
        }

        WhatsAppAccount::withoutGlobalScopes()
            ->where('confirmation_template_id', $template->id)
            ->update(['confirmation_template_id' => null, 'auto_confirmation_enabled' => false]);
        WhatsAppAccount::withoutGlobalScopes()
            ->where('thank_you_template_id', $template->id)
            ->update(['thank_you_template_id' => null]);

        $template->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template deleted.')]);

        return back();
    }

    /**
     * The number a new template belongs to: the one the form names, else
     * the default.
     */
    private function account(Request $request): WhatsAppAccount
    {
        return WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->when($request->integer('whatsapp_account_id'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('is_default')
            ->firstOr(fn () => abort(422, __('Link a WhatsApp number first.')));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $buttons = array_values(array_map(fn (array $b): array => [
            'type' => 'quick_reply',
            'text' => trim((string) $b['text']),
            'payload' => filled($b['payload'] ?? null) ? $b['payload'] : 'button_'.substr(md5((string) $b['text']), 0, 6),
        ], $data['buttons'] ?? []));

        return [
            'name' => trim($data['name']),
            'language' => $data['language'],
            'category' => $data['category'],
            'header_type' => $data['header_type'] ?? null,
            'header_text' => ($data['header_type'] ?? null) === 'text' ? ($data['header_text'] ?? null) : null,
            'body' => $data['body'],
            'footer' => $data['footer'] ?? null,
            'buttons' => $buttons,
        ];
    }

    private function assertUniqueName(WhatsAppAccount $account, string $name, string $language, ?int $exceptId = null): void
    {
        $metaName = WhatsAppTemplateService::metaName($name);

        $taken = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->where('language', $language)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->get(['id', 'name'])
            ->contains(fn (WhatsAppTemplate $t): bool => WhatsAppTemplateService::metaName($t->name) === $metaName);

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('A template with this name and language already exists.')]);
        }
    }
}
