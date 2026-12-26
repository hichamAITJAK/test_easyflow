<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Carbon;

/**
 * The informational usage counter (PRD 13.1): EasyFlow bills nothing, but
 * shows how many messages went out this month and what Meta will roughly
 * charge for them, so the owner understands their Meta invoice.
 */
class WhatsAppUsage
{
    /**
     * @return array{month: string, sent: int, delivered: int, read: int, failed: int, received: int, conversations: int, estimated_cost_usd: float, cost_per_conversation_usd: float, by_day: array<int, array{date: string, sent: int}>}
     */
    public function monthly(int $businessId, ?Carbon $month = null): array
    {
        $start = ($month ?? now())->copy()->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $rows = WhatsAppMessage::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereBetween('created_at', [$start, $end])
            ->toBase()
            ->selectRaw('direction, status, type, count(*) as aggregate')
            ->groupBy('direction', 'status', 'type')
            ->get();

        $count = fn (callable $where): int => (int) $rows->filter($where)->sum('aggregate');

        $sent = $count(fn ($r) => $r->direction === WhatsAppMessage::OUTBOUND && $r->status !== WhatsAppMessageStatus::FAILED->value && $r->status !== WhatsAppMessageStatus::QUEUED->value);

        // A template send opens a 24h conversation that Meta bills; the
        // text and list replies ride inside the window the customer's
        // own message opened, so only templates are counted.
        $conversations = $count(fn ($r) => $r->direction === WhatsAppMessage::OUTBOUND && $r->type === 'template' && ! in_array($r->status, [WhatsAppMessageStatus::FAILED->value, WhatsAppMessageStatus::QUEUED->value], true));

        $costPer = (float) config('services.whatsapp.utility_conversation_cost_usd', 0.04);

        $byDay = WhatsAppMessage::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('direction', WhatsAppMessage::OUTBOUND)
            ->whereBetween('created_at', [$start, $end])
            ->toBase()
            ->selectRaw('date(created_at) as day, count(*) as aggregate')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($r): array => ['date' => (string) $r->day, 'sent' => (int) $r->aggregate])
            ->all();

        return [
            'month' => $start->format('Y-m'),
            'sent' => $sent,
            'delivered' => $count(fn ($r) => $r->direction === WhatsAppMessage::OUTBOUND && in_array($r->status, [WhatsAppMessageStatus::DELIVERED->value, WhatsAppMessageStatus::READ->value], true)),
            'read' => $count(fn ($r) => $r->direction === WhatsAppMessage::OUTBOUND && $r->status === WhatsAppMessageStatus::READ->value),
            'failed' => $count(fn ($r) => $r->direction === WhatsAppMessage::OUTBOUND && $r->status === WhatsAppMessageStatus::FAILED->value),
            'received' => $count(fn ($r) => $r->direction === WhatsAppMessage::INBOUND),
            'conversations' => $conversations,
            'estimated_cost_usd' => round($conversations * $costPer, 2),
            'cost_per_conversation_usd' => $costPer,
            'by_day' => $byDay,
        ];
    }
}
