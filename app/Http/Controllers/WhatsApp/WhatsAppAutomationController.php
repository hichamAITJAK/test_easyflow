<?php

namespace App\Http\Controllers\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\StoreAutomationRequest;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Drawer-form automations (PRD 13.6, Phase 1): trigger → optional store
 * filter → send template, stored as the graph the Phase 2 canvas reads.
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

    public function update(StoreAutomationRequest $request, WhatsAppAutomation $automation): RedirectResponse
    {
        abort_unless($automation->business_id === $request->user()->business_id, 403);

        $data = $request->validated();
        $trigger = WhatsAppAutomationTrigger::from($data['trigger']);

        $automation->update([
            'name' => trim($data['name']),
            'trigger' => $trigger,
            'flow' => WhatsAppAutomation::linearFlow($trigger, (int) $data['template_id'], $data['store_ids'] ?? null),
            'is_active' => $data['is_active'] ?? $automation->is_active,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Automation updated.')]);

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
