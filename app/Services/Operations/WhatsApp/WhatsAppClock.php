<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\WhatsAppAccount;
use Carbon\CarbonImmutable;

/**
 * When a flow may move on: waits, "at 10:00" and quiet hours. Times are
 * the merchant's local clock; results are UTC, as stored.
 */
class WhatsAppClock
{
    /**
     * @param  array<string, mixed>  $data  a delay node's data
     */
    public function after(array $data): CarbonImmutable
    {
        if (($data['mode'] ?? 'delay') === 'at_time') {
            return $this->next((string) $data['time']);
        }

        $amount = (int) $data['amount'];

        return match ($data['unit']) {
            'minutes' => CarbonImmutable::now('UTC')->addMinutes($amount),
            'hours' => CarbonImmutable::now('UTC')->addHours($amount),
            // A day later at the same local time, whatever the clocks did.
            default => $this->now()->addDays($amount)->utc(),
        };
    }

    /**
     * The end of the quiet period we are in; null when sending is allowed.
     */
    public function quietUntil(WhatsAppAccount $account): ?CarbonImmutable
    {
        [$start, $end] = [$account->quiet_start, $account->quiet_end];

        if ($start === null || $end === null || $start === $end) {
            return null;
        }

        $time = $this->now()->format('H:i');
        $quiet = $start < $end
            ? $time >= $start && $time < $end
            : $time >= $start || $time < $end;

        return $quiet ? $this->next($end) : null;
    }

    /** The next occurrence of a local HH:MM. */
    private function next(string $time): CarbonImmutable
    {
        $now = $this->now();
        $at = $now->setTimeFromTimeString($time);

        return ($at->lte($now) ? $at->addDay() : $at)->utc();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('services.whatsapp.timezone', 'Africa/Casablanca'));
    }
}
