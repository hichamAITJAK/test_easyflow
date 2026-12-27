<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Models\Business;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The informational usage counter (PRD 13.1): EasyFlow bills nothing, but
 * shows what went out and what Meta will roughly charge for it, so the
 * owner understands their Meta invoice.
 *
 * Meta charges each delivered message by its category. Its webhook says
 * how it priced a message; until it does, a template counts as paid and
 * an answer as free. Days and hours are the merchant's local clock.
 */
class WhatsAppUsage
{
    public const PERIODS = ['7d', '30d', 'month', 'last_month'];

    public const NUMBER_PERIODS = ['24h', '7d', '30d'];

    public const CATEGORIES = ['utility', 'marketing', 'service'];

    private const SUMS = ['sent', 'delivered', 'read', 'failed', 'free', 'paid'];

    /**
     * The usage page: totals against the period before, and the same
     * messages by day, category, template and number.
     *
     * @return array<string, mixed>
     */
    public function overview(int $businessId, string $period, ?int $accountId = null, ?int $storeId = null): array
    {
        [$from, $to] = $this->range($period);
        [$previousFrom, $previousTo] = $this->before($from, $to);

        $rows = $this->rows($businessId, $from, $to, $accountId, $storeId);
        $answers = $this->answers($businessId, $from, $to, $accountId, $storeId);

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [...$this->sum($rows), ...$this->sumAnswers($answers)],
            'previous' => [
                ...$this->sum($this->rows($businessId, $previousFrom, $previousTo, $accountId, $storeId)),
                ...$this->sumAnswers($this->answers($businessId, $previousFrom, $previousTo, $accountId, $storeId)),
            ],
            'days' => $this->days($rows, $from, $to),
            'categories' => $rows->groupBy('category')
                ->map(fn (Collection $group, string $category): array => ['category' => $category, 'rate' => $this->rate($category), ...$this->sum($group)])
                ->sortBy(fn (array $row): int => (int) array_search($row['category'], self::CATEGORIES, true))
                ->values()
                ->all(),
            'templates' => $this->byTemplate($rows, $answers),
            'numbers' => $this->byNumber($businessId, $rows, $accountId),
        ];
    }

    /**
     * This month's cost against the business's own limit. A straight line:
     * what was spent per day so far, carried to the end of the month.
     *
     * @return array{limit: float|null, spent: float, projected: float, ends_on: string, passes_on: string|null}
     */
    public function budget(Business $business): array
    {
        [$from, $to] = $this->range('month');
        $spent = $this->sum($this->rows($business->id, $from, $to))['cost'];
        $perDay = $spent / $to->day;
        $limit = $business->whatsapp_monthly_budget === null ? null : (float) $business->whatsapp_monthly_budget;
        $projected = $perDay * $to->daysInMonth;

        return [
            'limit' => $limit,
            'spent' => $spent,
            'projected' => round($projected, 2),
            'ends_on' => $to->endOfMonth()->toDateString(),
            'passes_on' => $limit !== null && $spent < $limit && $projected > $limit
                ? $from->setDay(min($to->daysInMonth, (int) ceil($limit / $perDay)))->toDateString()
                : null,
        ];
    }

    /**
     * One number's page: its totals against the period before, and the
     * bars of its chart.
     *
     * @return array{totals: array<string, int|float>, previous: array<string, int|float>, bars: list<array{at: string, delivered: int, failed: int, waiting: int, sent: int, cost: float}>}
     */
    public function number(WhatsAppAccount $account, string $period, ?int $automationId = null): array
    {
        [$from, $to] = $this->range($period);
        [$previousFrom, $previousTo] = $this->before($from, $to);
        $rows = $this->rows($account->business_id, $from, $to, $account->id);

        return [
            'totals' => $this->sum($rows),
            'previous' => $this->sum($this->rows($account->business_id, $previousFrom, $previousTo, $account->id)),
            'bars' => $this->bars(
                $automationId === null ? $rows : $rows->where('automation_id', $automationId),
                $period,
                $from,
                $to,
            ),
        ];
    }

    /**
     * What each automation's messages did over the last 30 days.
     *
     * @param  array<int, int>  $automationIds
     * @return array<int, array{sent: int, read_rate: float|null}>
     */
    public function byAutomation(int $businessId, array $automationIds): array
    {
        return $this->outbound($businessId, CarbonImmutable::now()->subDays(30), CarbonImmutable::now())
            ->whereIn('m.automation_id', $automationIds)
            ->groupBy('m.automation_id')
            ->selectRaw('m.automation_id, count(*) as sent_total, sum(case when m.status in (?, ?) then 1 else 0 end) as delivered_total, sum(case when m.status = ? then 1 else 0 end) as read_total', [
                WhatsAppMessageStatus::DELIVERED->value, WhatsAppMessageStatus::READ->value, WhatsAppMessageStatus::READ->value,
            ])
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->automation_id => [
                'sent' => (int) $row->sent_total,
                'read_rate' => (int) $row->delivered_total > 0 ? (int) $row->read_total / (int) $row->delivered_total : null,
            ]])
            ->all();
    }

    /**
     * One line per day, number, store and template, for a spreadsheet.
     *
     * @return list<list<string|int|float>>
     */
    public function export(int $businessId, string $period, ?int $accountId = null, ?int $storeId = null): array
    {
        [$from, $to] = $this->range($period);
        $rows = $this->rows($businessId, $from, $to, $accountId, $storeId);
        $templates = $this->templates($rows);
        $numbers = WhatsAppAccount::withoutGlobalScopes()->where('business_id', $businessId)->pluck('display_phone_number', 'id');
        $stores = Store::withoutGlobalScopes()->where('business_id', $businessId)->pluck('name', 'id');

        $lines = [['date', 'number', 'store', 'template', 'category', ...self::SUMS, 'cost_usd']];

        $groups = $rows->groupBy(fn (array $row): string => implode('|', [$row['at']->toDateString(), $row['account_id'], $row['store_id'], $row['template_id'], $row['category']]))->sortKeys();

        foreach ($groups as $group) {
            $first = $group->first();
            $sums = $this->sum($group);

            $lines[] = [
                $first['at']->toDateString(),
                // Without its "+", which a spreadsheet takes for a formula.
                ltrim((string) ($numbers[$first['account_id']] ?? ''), '+'),
                $this->cell((string) ($stores[$first['store_id']] ?? '')),
                $this->cell((string) ($templates->get($first['template_id'])->name ?? '')),
                $first['category'],
                ...array_map(fn (string $key): int|float => $sums[$key], [...self::SUMS, 'cost']),
            ];
        }

        return $lines;
    }

    /**
     * Meta's price for one delivered message, in USD.
     */
    public function rate(string $category): float
    {
        return (float) config("services.whatsapp.cost_usd.{$category}", 0);
    }

    /**
     * @return array<string, float>
     */
    public function rates(): array
    {
        return array_combine(self::CATEGORIES, array_map($this->rate(...), self::CATEGORIES));
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} local
     */
    private function range(string $period): array
    {
        $now = CarbonImmutable::now($this->timezone());

        return match ($period) {
            '24h' => [$now->startOfHour()->subHours(23), $now],
            '7d' => [$now->startOfDay()->subDays(6), $now],
            'month' => [$now->startOfMonth(), $now],
            'last_month' => [$now->startOfMonth()->subMonth(), $now->startOfMonth()->subSecond()],
            default => [$now->startOfDay()->subDays(29), $now],
        };
    }

    /**
     * The same stretch of time right before, cut at the same hour, so a day
     * that has just begun is not compared with a whole one.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function before(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = (int) ceil($from->diffInDays($to));

        return [$from->subDays($days), $to->subDays($days)];
    }

    private function outbound(int $businessId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('whatsapp_messages as m')
            ->where('m.business_id', $businessId)
            ->where('m.direction', WhatsAppMessage::OUTBOUND)
            ->where('m.status', '!=', WhatsAppMessageStatus::QUEUED->value)
            ->where('m.created_at', '>=', $from->utc()->toDateTimeString())
            ->where('m.created_at', '<=', $to->utc()->toDateTimeString());
    }

    /**
     * What went out, summed per hour and per everything it is split by. The
     * hour comes out of the database in UTC and is made local here, where
     * MySQL and SQLite agree.
     *
     * @return Collection<int, covariant array{at: CarbonImmutable, account_id: int, template_id: int|null, automation_id: int|null, store_id: int|null, category: string, sent: int, delivered: int, read: int, failed: int, free: int, paid: int}>
     */
    private function rows(int $businessId, CarbonImmutable $from, CarbonImmutable $to, ?int $accountId = null, ?int $storeId = null): Collection
    {
        $arrived = "m.status in ('delivered', 'read')";
        $paid = "(m.billed = 1 or (m.billed is null and m.type = 'template'))";
        $timezone = $this->timezone();

        return $this->outbound($businessId, $from, $to)
            ->leftJoin('whatsapp_templates as t', 't.id', '=', 'm.template_id')
            ->leftJoin('orders as o', 'o.id', '=', 'm.order_id')
            ->when($accountId, fn (Builder $q) => $q->where('m.whatsapp_account_id', $accountId))
            ->when($storeId, fn (Builder $q) => $q->where('o.store_id', $storeId))
            ->groupBy('sent_hour', 'm.whatsapp_account_id', 'm.template_id', 'm.automation_id', 'o.store_id', 'price_category')
            ->selectRaw("substr(m.created_at, 1, 13) as sent_hour, m.whatsapp_account_id, m.template_id, m.automation_id, o.store_id,
                coalesce(m.billing_category, case when m.type = 'template' then coalesce(t.category, 'utility') else 'service' end) as price_category,
                count(*) as sent_total,
                sum(case when {$arrived} then 1 else 0 end) as delivered_total,
                sum(case when m.status = 'read' then 1 else 0 end) as read_total,
                sum(case when m.status = 'failed' then 1 else 0 end) as failed_total,
                sum(case when {$arrived} and {$paid} then 1 else 0 end) as paid_total")
            ->get()
            ->map(fn (object $row): array => [
                'at' => CarbonImmutable::parse($row->sent_hour.':00:00', 'UTC')->setTimezone($timezone),
                'account_id' => (int) $row->whatsapp_account_id,
                'template_id' => $row->template_id === null ? null : (int) $row->template_id,
                'automation_id' => $row->automation_id === null ? null : (int) $row->automation_id,
                'store_id' => $row->store_id === null ? null : (int) $row->store_id,
                'category' => (string) $row->price_category,
                'sent' => (int) $row->sent_total,
                'delivered' => (int) $row->delivered_total,
                'read' => (int) $row->read_total,
                'failed' => (int) $row->failed_total,
                'free' => (int) $row->delivered_total - (int) $row->paid_total,
                'paid' => (int) $row->paid_total,
            ]);
    }

    /**
     * Messages answered with a tap, and the orders those taps confirmed:
     * only what the bot confirmed itself, never a test order.
     *
     * @return Collection<int, covariant array{template_id: int|null, replied: int, confirmed: int}>
     */
    private function answers(int $businessId, CarbonImmutable $from, CarbonImmutable $to, ?int $accountId = null, ?int $storeId = null): Collection
    {
        return DB::table('whatsapp_messages as m')
            ->leftJoin('orders as o', 'o.id', '=', 'm.order_id')
            ->where('m.business_id', $businessId)
            ->where('m.direction', WhatsAppMessage::INBOUND)
            ->where('m.type', 'button')
            ->where('m.created_at', '>=', $from->utc()->toDateTimeString())
            ->where('m.created_at', '<=', $to->utc()->toDateTimeString())
            ->when($accountId, fn (Builder $q) => $q->where('m.whatsapp_account_id', $accountId))
            ->when($storeId, fn (Builder $q) => $q->where('o.store_id', $storeId))
            ->groupBy('m.template_id')
            ->selectRaw('m.template_id, count(distinct m.reply_to_meta_message_id) as replied_total,
                count(distinct case when m.button_payload = ? and o.is_test = ? and exists (
                    select 1 from order_status_events e where e.order_id = m.order_id and e.to_status = ? and e.note = ?
                ) then m.order_id end) as confirmed_total', [
                WhatsAppTemplate::BUTTON_CONFIRM, false, OrderConfirmationStatus::CONFIRMED->value, WhatsAppInboundHandler::NOTE_CUSTOMER,
            ])
            ->get()
            ->map(fn (object $row): array => [
                'template_id' => $row->template_id === null ? null : (int) $row->template_id,
                'replied' => (int) $row->replied_total,
                'confirmed' => (int) $row->confirmed_total,
            ]);
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return array{sent: int, delivered: int, read: int, failed: int, free: int, paid: int, cost: float}
     */
    private function sum(Collection $rows): array
    {
        return [
            'sent' => (int) $rows->sum('sent'),
            'delivered' => (int) $rows->sum('delivered'),
            'read' => (int) $rows->sum('read'),
            'failed' => (int) $rows->sum('failed'),
            'free' => (int) $rows->sum('free'),
            'paid' => (int) $rows->sum('paid'),
            'cost' => round((float) $rows->sum(fn (array $row): float => $row['paid'] * $this->rate($row['category'])), 4),
        ];
    }

    /**
     * @param  Collection<int, covariant array{template_id: int|null, replied: int, confirmed: int}>  $answers
     * @return array{replied: int, confirmed: int}
     */
    private function sumAnswers(Collection $answers): array
    {
        return ['replied' => (int) $answers->sum('replied'), 'confirmed' => (int) $answers->sum('confirmed')];
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return list<array{date: string, sent: array<string, int>, cost: array<string, float>}>
     */
    private function days(Collection $rows, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byDay = $rows->groupBy(fn (array $row): string => $row['at']->toDateString());
        $days = [];

        for ($day = $from; $day < $to; $day = $day->addDay()) {
            $group = $byDay->get($day->toDateString(), collect());
            $sums = collect(self::CATEGORIES)->mapWithKeys(fn (string $category): array => [$category => $this->sum($group->where('category', $category))]);

            $days[] = [
                'date' => $day->toDateString(),
                'sent' => $sums->map(fn (array $s): int => $s['sent'])->all(),
                'cost' => $sums->map(fn (array $s): float => $s['cost'])->all(),
            ];
        }

        return $days;
    }

    /**
     * An hour, six hours or a day per bar.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return list<array{at: string, delivered: int, failed: int, waiting: int, sent: int, cost: float}>
     */
    private function bars(Collection $rows, string $period, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $hours = match ($period) {
            '24h' => 1,
            '7d' => 6,
            default => 24,
        };
        $slot = fn (CarbonImmutable $at): string => $at->setTime(intdiv($at->hour, $hours) * $hours, 0)->format('Y-m-d\TH:i');
        $groups = $rows->groupBy(fn (array $row): string => $slot($row['at']));
        // To the end of the day, so a week always has the same bars.
        $end = $hours === 1 ? $to : $to->endOfDay();
        $bars = [];

        for ($at = $from; $at <= $end; $at = $at->addHour()) {
            $bars[$slot($at)] ??= null;
        }

        return array_map(function (string $key) use ($groups): array {
            $sums = $this->sum($groups->get($key, collect()));

            return [
                'at' => $key,
                'delivered' => $sums['delivered'],
                'failed' => $sums['failed'],
                'waiting' => $sums['sent'] - $sums['delivered'] - $sums['failed'],
                'sent' => $sums['sent'],
                'cost' => $sums['cost'],
            ];
        }, array_keys($bars));
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @param  Collection<int, covariant array{template_id: int|null, replied: int, confirmed: int}>  $answers
     * @return list<array<string, mixed>>
     */
    private function byTemplate(Collection $rows, Collection $answers): array
    {
        $templates = $this->templates($rows);
        $answers = $answers->keyBy('template_id');

        return array_values($rows->whereNotNull('template_id')
            ->groupBy('template_id')
            ->map(fn (Collection $group, int $id): array => [
                'id' => $id,
                'name' => $templates->get($id)->name ?? '',
                'language' => $templates->get($id)->language ?? '',
                'category' => $templates->get($id)?->category->value ?? 'utility',
                'account_id' => $group->first()['account_id'],
                ...$this->sum($group),
                'replied' => $answers->get($id)['replied'] ?? 0,
                'confirmed' => $answers->get($id)['confirmed'] ?? 0,
            ])
            ->all());
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function byNumber(int $businessId, Collection $rows, ?int $accountId): array
    {
        return array_values(WhatsAppAccount::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->when($accountId, fn ($q) => $q->whereKey($accountId))
            ->with('stores:id,name')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get()
            ->map(fn (WhatsAppAccount $account): array => [
                'id' => $account->id,
                'phone' => $account->display_phone_number,
                'name' => $account->verified_name,
                'is_default' => $account->is_default,
                'stores' => $account->stores->pluck('name')->all(),
                ...$this->sum($rows->where('account_id', $account->id)),
            ])
            ->all());
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return Collection<int, WhatsAppTemplate>
     */
    private function templates(Collection $rows): Collection
    {
        return WhatsAppTemplate::withoutGlobalScopes()
            ->whereKey($rows->pluck('template_id')->filter()->unique()->values()->all())
            ->get(['id', 'name', 'language', 'category'])
            ->keyBy('id')
            ->toBase();
    }

    /** A name a spreadsheet would run as a formula is kept as text. */
    private function cell(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }

    private function timezone(): string
    {
        return (string) config('services.whatsapp.timezone', 'Africa/Casablanca');
    }
}
