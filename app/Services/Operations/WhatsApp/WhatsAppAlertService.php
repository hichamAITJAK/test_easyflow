<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAlert;
use App\Notifications\WhatsAppAlertNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings a person in: the customer appears under WhatsApp → Requests, and
 * the order's agent gets a push, or the admins when it has none.
 */
class WhatsAppAlertService
{
    /** How long the bot stays out of a chat nobody marked as done. */
    public const PAUSE_HOURS = 24;

    /** Reasons the admins hear about even when the order has an agent. */
    private const FOR_ADMINS = ['problem', 'delivery_delayed', 'rate_bad'];

    /**
     * One open request per customer and reason: a second one refreshes it
     * without another push.
     */
    public function raise(WhatsAppAccount $account, ?Order $order, string $phone, string $reason, ?string $message = null, ?string $automationName = null, bool $pause = false): WhatsAppAlert
    {
        $hash = WhatsAppOptoutService::hash($phone);
        $until = $pause ? now()->addHours(self::PAUSE_HOURS) : null;

        $open = WhatsAppAlert::withoutGlobalScopes()
            ->where('business_id', $account->business_id)
            ->where('customer_phone_hash', $hash)
            ->where('reason', $reason)
            ->where('automation_name', $automationName)
            ->whereNull('resolved_at')
            ->first();

        if ($open !== null) {
            $open->fill([
                'order_id' => $order->id ?? $open->order_id,
                'message' => $message ?? $open->message,
                'pauses_until' => $until ?? $open->pauses_until,
            ]);
            $open->touch();

            return $open;
        }

        $alert = WhatsAppAlert::withoutGlobalScopes()->create([
            'business_id' => $account->business_id,
            'whatsapp_account_id' => $account->id,
            'order_id' => $order?->id,
            'customer_phone' => $phone,
            'customer_phone_hash' => $hash,
            'reason' => $reason,
            'automation_name' => $automationName,
            'message' => $message,
            'pauses_until' => $until,
        ]);

        $this->push($alert, $order);

        return $alert;
    }

    /** The customer asked for a person who has not answered yet. */
    public function isPaused(int $businessId, string $phone): bool
    {
        return WhatsAppAlert::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('customer_phone_hash', WhatsAppOptoutService::hash($phone))
            ->whereNull('resolved_at')
            ->where('pauses_until', '>', now())
            ->exists();
    }

    private function push(WhatsAppAlert $alert, ?Order $order): void
    {
        try {
            $agent = $order?->assigned_agent_id
                ? User::where('business_id', $alert->business_id)->find($order->assigned_agent_id)
                : null;
            $people = $agent ? collect([$agent]) : collect();

            if ($agent === null || in_array($alert->reason, self::FOR_ADMINS, true)) {
                $people = $people->concat(User::where('business_id', $alert->business_id)->where('role', UserRole::ADMIN)->get());
            }

            $people->unique('id')->each(fn (User $user) => $user->notify(new WhatsAppAlertNotification($alert, $order?->reference)));
        } catch (Throwable $e) {
            // The request is on the page either way.
            Log::warning("WhatsApp alert #{$alert->id} push failed: ".get_class($e));
        }
    }
}
