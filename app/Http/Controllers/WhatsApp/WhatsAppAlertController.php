<?php

namespace App\Http\Controllers\WhatsApp;

use App\Http\Controllers\Controller;
use App\Http\Controllers\WhatsApp\Concerns\ResolvesWhatsAppAccount;
use App\Models\WhatsAppAlert;
use App\Models\WhatsAppChat;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requests: the customers who wait for a person on WhatsApp, latest first.
 */
class WhatsAppAlertController extends Controller
{
    use ResolvesWhatsAppAccount;

    public function index(Request $request): Response
    {
        $account = $this->account($request);

        $chats = WhatsAppChat::where('whatsapp_account_id', $account?->id)->pluck('id', 'customer_phone_hash');

        return Inertia::render('whatsapp/requests', [
            'account' => $this->accountPayload($account),
            'accounts' => $this->switcher($request),
            'alerts' => WhatsAppAlert::where('business_id', $request->user()->business_id)
                ->where('whatsapp_account_id', $account?->id)
                ->whereNull('resolved_at')
                ->with('order:id,reference,customer_name')
                ->latest('updated_at')
                ->limit(200)
                ->get()
                ->map(fn (WhatsAppAlert $alert): array => [
                    'id' => $alert->id,
                    'reason' => $alert->reason,
                    'automation_name' => $alert->automation_name,
                    'message' => $alert->message,
                    'phone' => PhoneNumber::format($alert->customer_phone) ?? $alert->customer_phone,
                    'whatsapp' => WhatsAppCloudClient::recipient($alert->customer_phone),
                    'chat_id' => $chats[$alert->customer_phone_hash] ?? null,
                    'order_id' => $alert->order?->id,
                    'order_reference' => $alert->order?->reference,
                    'customer_name' => $alert->order?->customer_name,
                    'paused' => (bool) $alert->pauses_until?->isFuture(),
                    'updated_at' => $alert->updated_at?->toISOString(),
                ]),
        ]);
    }

    public function resolve(Request $request, WhatsAppAlert $alert): RedirectResponse
    {
        abort_unless($alert->business_id === $request->user()->business_id, 403);

        $alert->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Request done.')]);

        return back();
    }
}
