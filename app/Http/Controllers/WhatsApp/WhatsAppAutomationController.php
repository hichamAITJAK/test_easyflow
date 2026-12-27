<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\SaveAutomationFlowRequest;
use App\Http\Requests\WhatsApp\StoreAutomationRequest;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use App\Services\Operations\WhatsApp\WhatsAppFlowValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Automations (PRD 13.6): a quick form for "when X, send Y", and the
 * canvas for everything else. Both write the same graph.
 */
class WhatsAppAutomationController extends Controller
{
    public function store(StoreAutomationRequest $request): RedirectResponse
    {
        $account = WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->when($request->integer('whatsapp_account_id'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('is_default')
            ->firstOr(fn () => abort(422, __('Link a WhatsApp number first.')));

        $data = $request->validated();
        $trigger = WhatsAppAutomationTrigger::from($data['trigger']);

        WhatsAppAutomation::create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'name' => trim($data['name']),
            'trigger' => $trigger,
            'flow' => WhatsAppAutomation::linearFlow($trigger, (int) $data['template_id'], $data['store_ids'] ?? null),
            'is_active' => $data['is_active'] ?? true,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Automation created.')]);

        return back();
    }

    /**
     * A new flow from the canvas.
     */
    public function storeFlow(SaveAutomationFlowRequest $request, WhatsAppFlowValidator $validator): RedirectResponse
    {
        $account = WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->findOrFail($request->integer('whatsapp_account_id'));

        $automation = new WhatsAppAutomation(['business_id' => $account->business_id, 'whatsapp_account_id' => $account->id]);
        $this->saveFlow($automation, $request, $validator, $account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Automation created.')]);

        return to_route('whatsapp.automations.edit', $automation);
    }

    /**
     * Orders already waiting in this flow continue from their step in the
     * new version, or are dropped if that step is gone.
     */
    public function updateFlow(SaveAutomationFlowRequest $request, WhatsAppAutomation $automation, WhatsAppFlowValidator $validator): RedirectResponse
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        $this->saveFlow($automation, $request, $validator, $automation->account()->firstOrFail());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Automation updated.')]);

        return back();
    }

    private function saveFlow(WhatsAppAutomation $automation, SaveAutomationFlowRequest $request, WhatsAppFlowValidator $validator, WhatsAppAccount $account): void
    {
        $flow = $validator->validate((array) $request->input('flow'), $account);
        $trigger = collect($flow['nodes'])->firstWhere('type', 'trigger');

        $automation->fill([
            'name' => trim((string) $request->validated('name')),
            'trigger' => WhatsAppAutomationTrigger::from($trigger['data']['trigger']),
            'flow' => $flow,
            'is_active' => $request->boolean('is_active'),
        ])->save();
    }

    /**
     * One change for every automation ticked in the list.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['enable', 'disable', 'delete'])],
        ]);

        $automations = WhatsAppAutomation::where('business_id', $request->user()->business_id)->whereKey($data['ids']);
        $count = $data['action'] === 'delete'
            ? $automations->delete()
            : $automations->update(['is_active' => $data['action'] === 'enable']);

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($data['action']) {
            'enable' => __('Automations turned on: :count.', ['count' => $count]),
            'disable' => __('Automations turned off: :count.', ['count' => $count]),
            default => __('Automations deleted: :count.', ['count' => $count]),
        }]);

        return back();
    }

    public function toggle(Request $request, WhatsAppAutomation $automation): RedirectResponse
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        $automation->update(['is_active' => $request->boolean('is_active', ! $automation->is_active)]);

        return back();
    }

    public function destroy(Request $request, WhatsAppAutomation $automation): RedirectResponse
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        $automation->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Automation deleted.')]);

        return back();
    }
}
