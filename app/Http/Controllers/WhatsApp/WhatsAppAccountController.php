<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Enums\WhatsAppTemplateStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\UpdateAccountSettingsRequest;
use App\Models\Business;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class WhatsAppAccountController extends Controller
{
    public function __construct(private readonly WhatsAppAccountService $accounts) {}

    /**
     * Finish Embedded Signup. The browser posts the one-time code and the
     * ids Meta's signup window messaged it; a developer may instead paste
     * a token straight from Meta Business Manager.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required_without:access_token', 'nullable', 'string', 'max:2000'],
            'access_token' => ['required_without:code', 'nullable', 'string', 'max:2000'],
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
        ]);

        $business = Business::findOrFail($request->user()->business_id);

        try {
            $account = filled($data['access_token'] ?? null)
                ? $this->accounts->linkWithToken($business, $data['waba_id'], $data['phone_number_id'], $data['access_token'])
                : $this->accounts->link($business, $data['code'], $data['waba_id'], $data['phone_number_id']);
        } catch (RequestException $e) {
            $detail = $e->response->json('error.message') ?? $e->response->json('error.error_user_msg');
            // Not Meta's message: it can quote the token back.
            Log::warning('WhatsApp link failed for business #'.$business->id.': HTTP '.$e->response->status().', code '.$e->response->json('error.code'));

            throw ValidationException::withMessages(['link' => __('Meta refused the link: :detail', ['detail' => $detail ?? __('unknown error')])]);
        } catch (Throwable $e) {
            Log::error('WhatsApp link failed for business #'.$business->id.': '.get_class($e));

            throw ValidationException::withMessages(['link' => __('Meta could not be reached. Try again in a moment.')]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('WhatsApp number :number linked.', ['number' => $account->display_phone_number ?? '']),
        ]);

        return to_route('whatsapp.numbers.show', $account);
    }

    public function replaceToken(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $data = $request->validate(['access_token' => ['required', 'string', 'max:2000']]);

        try {
            $this->accounts->replaceToken($account, $data['access_token']);
        } catch (RequestException $e) {
            Log::warning("WhatsApp token replacement refused for number #{$account->id}: HTTP {$e->response->status()}, code ".$e->response->json('error.code'));

            throw ValidationException::withMessages(['access_token' => $e->response->serverError()
                ? __('Meta could not be reached. Try again in a moment.')
                : __('Meta refused this token for this number. Check that it has both permissions and access to your WhatsApp account.')]);
        } catch (Throwable $e) {
            Log::error("WhatsApp token replacement failed for number #{$account->id}: ".get_class($e));

            throw ValidationException::withMessages(['access_token' => __('Meta could not be reached. Try again in a moment.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Token replaced. The number is active.')]);

        return back();
    }

    /**
     * Auto-confirmation on/off and which templates it uses.
     */
    public function update(UpdateAccountSettingsRequest $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $data = $request->validated();

        $account->update([
            'auto_confirmation_enabled' => (bool) $data['auto_confirmation_enabled'],
            'confirmation_template_id' => $data['confirmation_template_id'] ?? null,
            'thank_you_template_id' => $data['thank_you_template_id'] ?? null,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('WhatsApp settings saved.')]);

        return back();
    }

    public function makeDefault(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $this->accounts->makeDefault($account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':number is now the default number.', ['number' => $account->display_phone_number ?? ''])]);

        return back();
    }

    /**
     * Which stores send from this number.
     */
    public function assignStores(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $data = $request->validate([
            'store_ids' => ['present', 'array'],
            'store_ids.*' => ['integer', Rule::exists('stores', 'id')->where('business_id', $request->user()->business_id)],
        ]);

        $this->accounts->assignStores($account, array_map('intval', $data['store_ids']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Store assignment saved.')]);

        return back();
    }

    /**
     * The other way round: which number one store sends from.
     */
    public function assignNumber(Request $request, Store $store): RedirectResponse
    {
        $businessId = $request->user()->business_id;
        abort_unless($store->business_id === $businessId, 403);

        $data = $request->validate([
            'whatsapp_account_id' => ['present', 'nullable', 'integer', Rule::exists('whatsapp_accounts', 'id')->where('business_id', $businessId)],
        ]);

        $this->accounts->assignNumber($store, WhatsAppAccount::whereKey($data['whatsapp_account_id'])->first());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Store assignment saved.')]);

        return back();
    }

    /**
     * An approved template to the team's own phone, to see it arrive.
     */
    public function test(Request $request, WhatsAppAccount $account, WhatsAppMessenger $messenger): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:24', 'regex:/^\+?\d[\d\s-]{7,}$/'],
            'template_id' => ['required', 'integer', Rule::exists('whatsapp_templates', 'id')
                ->where('whatsapp_account_id', $account->id)
                ->where('status', WhatsAppTemplateStatus::APPROVED->value)],
        ], [
            'phone.regex' => __('Enter a phone number, such as 06 12 34 56 78 or +212 612 345 678.'),
        ]);

        $message = $messenger->sendTest($account, WhatsAppTemplate::whereKey($data['template_id'])->firstOrFail(), $data['phone']);

        if ($message->status === WhatsAppMessageStatus::FAILED) {
            throw ValidationException::withMessages(['phone' => __('Meta did not accept the message. Check the phone number, and that this number can send.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Test message sent.')]);

        return back();
    }

    /**
     * When automations hold their messages; both null turns it off.
     */
    public function quietHours(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $data = $request->validate([
            'quiet_start' => ['present', 'nullable', 'required_with:quiet_end', 'date_format:H:i'],
            'quiet_end' => ['present', 'nullable', 'required_with:quiet_start', 'date_format:H:i', 'different:quiet_start'],
        ]);

        $account->update($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Quiet hours saved.')]);

        return back();
    }

    public function refresh(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $this->accounts->refresh($account);

        return back();
    }

    public function destroy(Request $request, WhatsAppAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $request->user()->business_id, 403);

        $this->accounts->unlink($account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('WhatsApp number unlinked.')]);

        return to_route('whatsapp.index');
    }
}
