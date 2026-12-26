<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppAccount;
use App\Services\Operations\WhatsApp\WhatsAppInboundHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one platform webhook Meta calls for every linked number (PRD 13.9).
 *
 * GET is Meta's subscription handshake: echo hub.challenge when the
 * verify token matches. POST carries message statuses, inbound messages
 * and template reviews; each is routed to the account owning the phone
 * number (or WABA) it names. Every POST answers 200 — Meta retries
 * anything else for days and would replay events we already handled.
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly WhatsAppInboundHandler $handler) {}

    public function verify(Request $request): Response
    {
        $expected = (string) config('services.whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe' && $expected !== '' && hash_equals($expected, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function handle(Request $request): JsonResponse
    {
        if (! $this->signed($request)) {
            Log::warning('WhatsApp webhook rejected: bad or missing X-Hub-Signature-256.');

            return response()->json(['error' => 'Invalid webhook signature.'], 401);
        }

        $payload = $request->json()->all();

        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json(['received' => true]);
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            $wabaId = (string) ($entry['id'] ?? '');

            foreach ($entry['changes'] ?? [] as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $field = (string) ($change['field'] ?? '');

                try {
                    $this->dispatch($field, $wabaId, $value);
                } catch (Throwable $e) {
                    // One bad event must not make Meta replay the batch.
                    Log::error("WhatsApp webhook [{$field}] failed: ".get_class($e).': '.$e->getMessage());
                }
            }
        }

        return response()->json(['received' => true]);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function dispatch(string $field, string $wabaId, array $value): void
    {
        if ($field === 'messages') {
            $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
            $account = $phoneNumberId === '' ? null : WhatsAppAccount::withoutGlobalScopes()->where('phone_number_id', $phoneNumberId)->first();

            if ($account) {
                $this->handler->handleValue($account, $value);
            }

            return;
        }

        if ($field === 'message_template_status_update') {
            $accounts = WhatsAppAccount::withoutGlobalScopes()->where('waba_id', $wabaId)->get();

            foreach ($accounts as $account) {
                $this->handler->handleTemplateUpdate($account, $value);
            }

            return;
        }

        if ($field === 'phone_number_quality_update') {
            $phoneNumberId = (string) ($value['phone_number_id'] ?? ($value['metadata']['phone_number_id'] ?? ''));

            WhatsAppAccount::withoutGlobalScopes()
                ->when($phoneNumberId !== '', fn ($q) => $q->where('phone_number_id', $phoneNumberId), fn ($q) => $q->where('waba_id', $wabaId))
                ->update(array_filter([
                    'quality_rating' => isset($value['current_limit']) || isset($value['event']) ? ($value['event'] ?? null) : null,
                    'messaging_tier' => $value['current_limit'] ?? null,
                ]));
        }
    }

    /**
     * X-Hub-Signature-256 is "sha256=" + HMAC-SHA256 of the raw body with
     * the platform app secret. With no secret configured nothing is
     * accepted: an unsigned "confirmed" must never move an order.
     */
    private function signed(Request $request): bool
    {
        $secret = (string) config('services.whatsapp.app_secret');
        $header = (string) $request->header('X-Hub-Signature-256');

        if ($secret === '' || $header === '') {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $header);
    }
}
