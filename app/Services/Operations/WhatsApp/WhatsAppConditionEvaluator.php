<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\Scopes\BusinessScope;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Str;

/**
 * Condition groups (PRD 13.6): AND inside a group, OR between groups.
 */
class WhatsAppConditionEvaluator
{
    /** Statuses that each record one call the customer did not take. */
    private const MISSED_CALLS = ['no_answer', 'busy', 'voicemail'];

    /**
     * @param  array<int, array<int, array{field: string, op: string, value: mixed}>>  $groups
     */
    public function passes(array $groups, Order $order): bool
    {
        foreach ($groups as $group) {
            $all = $group !== [];

            foreach ($group as $rule) {
                if (! $this->rule($rule, $order)) {
                    $all = false;
                    break;
                }
            }

            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{field: string, op: string, value: mixed}  $rule
     */
    private function rule(array $rule, Order $order): bool
    {
        $value = $rule['value'];

        return match ($rule['field']) {
            'store_id' => $this->inList((string) $order->store_id, $value, $rule['op']),
            'source_platform' => $this->inList((string) $order->source_platform, $value, $rule['op']),
            'confirmation_status' => $this->inList($order->confirmation_status->value, $value, $rule['op']),
            'customer_city' => $this->inList(
                $this->fold((string) $order->customer_city),
                array_map(fn ($city): string => $this->fold((string) $city), (array) $value),
                $rule['op'],
            ),
            'total_amount' => $this->compare((float) $order->total_amount, (float) $value, $rule['op']),
            'call_attempts' => $this->compare($this->missedCalls($order), (float) $value, $rule['op']),
            'customer_type' => $this->isReturning($order) === ($value === 'returning'),
            'is_blacklisted' => (bool) $order->is_blacklist_flagged === ($value === 'yes'),
            'customer_replied' => $this->hasReplied($order) === ($value === 'yes'),
            default => false,
        };
    }

    private function inList(string $actual, mixed $list, string $op): bool
    {
        $found = in_array($actual, array_map('strval', (array) $list), true);

        return $op === 'not_in' ? ! $found : $found;
    }

    private function compare(float $actual, float $expected, string $op): bool
    {
        return $op === 'lte' ? $actual <= $expected : $actual >= $expected;
    }

    /** "Fès", "FES " and "fes" are one city. */
    private function fold(string $city): string
    {
        return Str::of($city)->ascii()->lower()->squish()->toString();
    }

    private function missedCalls(Order $order): int
    {
        return OrderStatusEvent::withoutGlobalScope(BusinessScope::class)
            ->where('order_id', $order->id)
            ->whereIn('to_status', self::MISSED_CALLS)
            ->count();
    }

    /** The customer ordered from this business before this order. */
    private function isReturning(Order $order): bool
    {
        return Order::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $order->business_id)
            ->where('customer_phone_hash', $order->customer_phone_hash)
            ->where('is_test', false)
            ->where('id', '<', $order->id)
            ->exists();
    }

    private function hasReplied(Order $order): bool
    {
        return WhatsAppMessage::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('direction', WhatsAppMessage::INBOUND)
            ->exists();
    }
}
