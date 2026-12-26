<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\Customer;
use App\Models\CustomerBlacklistEntry;
use App\Models\CustomerOptout;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Who a campaign goes to (PRD 13.7): the merchant's customers through
 * filters, or an uploaded list. Blacklisted numbers, opt-outs and
 * duplicates never make it in.
 */
class WhatsAppCampaignAudience
{
    public const MAX_ROWS = 10000;

    /** Accepted CSV headers, French spellings included. */
    private const HEADERS = [
        'phone' => ['phone', 'telephone', 'téléphone', 'tel', 'gsm', 'mobile', 'numero', 'numéro', 'whatsapp'],
        'name' => ['name', 'nom', 'client', 'nom complet', 'full name'],
        'city' => ['city', 'ville'],
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{matched: int, blacklisted: int, opted_out: int, invalid: int, duplicates: int, recipients: int}
     */
    public function countCustomers(int $businessId, array $filters): array
    {
        $matched = $this->customers($businessId, $filters)->count();
        $recipients = $this->reachable($businessId, $filters)->count();
        $blacklisted = $this->customers($businessId, $filters)->where(fn (Builder $q) => $this->whereBlacklisted($q, $businessId))->count();

        return [
            'matched' => $matched,
            'blacklisted' => $blacklisted,
            'opted_out' => $matched - $blacklisted - $recipients,
            'invalid' => 0,
            'duplicates' => 0,
            'recipients' => $recipients,
        ];
    }

    /**
     * Freeze a filtered audience into recipient rows. Name and phone are
     * copied as stored, already encrypted, so this is one statement
     * whatever the size.
     */
    public function materialize(WhatsAppCampaign $campaign): int
    {
        return DB::transaction(function () use ($campaign): int {
            $this->clear($campaign);

            $now = now()->toDateTimeString();
            $source = $this->reachable($campaign->business_id, $campaign->audience ?? [])
                ->toBase()
                ->select(['name', 'phone', 'phone_hash', 'city'])
                ->selectRaw('? as campaign_id, ? as business_id, ? as status, ? as created_at, ? as updated_at', [
                    $campaign->id, $campaign->business_id, WhatsAppCampaignRecipient::PENDING, $now, $now,
                ]);

            return DB::table('whatsapp_campaign_recipients')->insertUsing(
                ['name', 'phone', 'phone_hash', 'city', 'campaign_id', 'business_id', 'status', 'created_at', 'updated_at'],
                $source,
            );
        });
    }

    public function clear(WhatsAppCampaign $campaign): void
    {
        WhatsAppCampaignRecipient::withoutGlobalScopes()->where('campaign_id', $campaign->id)->delete();
    }

    /**
     * Replace the campaign's recipients with a parsed file's.
     *
     * @param  array<string, array{name: string|null, phone: string, city: string|null}>  $people  keyed by phone hash
     */
    public function store(WhatsAppCampaign $campaign, array $people): void
    {
        DB::transaction(function () use ($campaign, $people): void {
            $this->clear($campaign);

            foreach (array_chunk($people, 500, true) as $chunk) {
                $rows = [];

                foreach ($chunk as $hash => $person) {
                    $rows[] = (new WhatsAppCampaignRecipient([
                        'campaign_id' => $campaign->id,
                        'business_id' => $campaign->business_id,
                        ...$person,
                        'phone_hash' => $hash,
                        'status' => WhatsAppCampaignRecipient::PENDING,
                    ]))->getAttributes() + ['created_at' => now(), 'updated_at' => now()];
                }

                DB::table('whatsapp_campaign_recipients')->insert($rows);
            }
        });
    }

    /** The same people for another campaign, ciphertext copied as is. */
    public function copy(WhatsAppCampaign $from, WhatsAppCampaign $to): int
    {
        $now = now()->toDateTimeString();

        return DB::table('whatsapp_campaign_recipients')->insertUsing(
            ['name', 'phone', 'phone_hash', 'city', 'campaign_id', 'business_id', 'status', 'created_at', 'updated_at'],
            DB::table('whatsapp_campaign_recipients')
                ->where('campaign_id', $from->id)
                ->whereNotNull('phone')
                ->select(['name', 'phone', 'phone_hash', 'city'])
                ->selectRaw('? as campaign_id, ? as business_id, ? as status, ? as created_at, ? as updated_at', [
                    $to->id, $to->business_id, WhatsAppCampaignRecipient::PENDING, $now, $now,
                ]),
        );
    }

    /**
     * Read an uploaded list. `counts` is null when the file has no phone
     * column.
     *
     * @return array{counts: array{matched: int, blacklisted: int, opted_out: int, invalid: int, duplicates: int, recipients: int}|null, people: array<string, array{name: string|null, phone: string, city: string|null}>}
     */
    public function readFile(int $businessId, UploadedFile $file): array
    {
        // Excel in French saves semicolons, often in Windows-1252.
        $content = (string) file_get_contents($file->getRealPath());

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $content = preg_replace('/^\x{FEFF}/u', '', $content) ?? $content;
        $firstLine = strtok($content, "\r\n") ?: '';
        $separator = collect([';', ',', "\t"])->sortByDesc(fn (string $s): int => substr_count($firstLine, $s))->first();

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return ['counts' => null, 'people' => []];
        }

        fwrite($handle, $content);
        rewind($handle);

        $columns = $this->columns(fgetcsv($handle, null, $separator, '"', '') ?: []);

        if (! isset($columns['phone'])) {
            fclose($handle);

            return ['counts' => null, 'people' => []];
        }

        $people = [];
        $rows = $invalid = $duplicates = 0;

        while (($row = fgetcsv($handle, null, $separator, '"', '')) !== false && $rows < self::MAX_ROWS) {
            if (trim(implode('', array_map(strval(...), $row))) === '') {
                continue;
            }

            $rows++;
            $value = fn (string $key): ?string => isset($columns[$key]) && trim((string) ($row[$columns[$key]] ?? '')) !== ''
                ? mb_substr(trim((string) $row[$columns[$key]]), 0, 190)
                : null;
            $phone = $this->moroccan((string) $value('phone'));

            if ($phone === null) {
                $invalid++;

                continue;
            }

            $hash = hash('sha256', $phone);

            if (isset($people[$hash])) {
                $duplicates++;

                continue;
            }

            $people[$hash] = ['name' => $value('name'), 'phone' => $phone, 'city' => $value('city')];
        }

        fclose($handle);

        $hashes = array_map(strval(...), array_keys($people));
        $blacklisted = $this->flagged($hashes, fn (array $chunk): array => [
            ...CustomerBlacklistEntry::withoutGlobalScopes()->where('business_id', $businessId)->whereIn('phone_hash', $chunk)->pluck('phone_hash')->all(),
            ...Customer::withoutGlobalScopes()->where('business_id', $businessId)->where('is_blacklisted', true)->whereIn('phone_hash', $chunk)->pluck('phone_hash')->all(),
        ]);
        $people = array_diff_key($people, $blacklisted);
        $optedOut = array_intersect_key($people, $this->flagged($hashes, fn (array $chunk): array => CustomerOptout::withoutGlobalScopes()
            ->where('business_id', $businessId)->whereIn('phone_hash', $chunk)->pluck('phone_hash')->all()));
        $people = array_diff_key($people, $optedOut);

        return [
            'counts' => [
                'matched' => $rows,
                'blacklisted' => count($blacklisted),
                'opted_out' => count($optedOut),
                'invalid' => $invalid,
                'duplicates' => $duplicates,
                'recipients' => count($people),
            ],
            'people' => $people,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Customer>
     */
    private function customers(int $businessId, array $filters): Builder
    {
        $days = max(1, (int) ($filters['days'] ?? 90));

        return Customer::withoutGlobalScopes()
            ->where('customers.business_id', $businessId)
            ->whereNotNull('phone_hash')
            ->whereNotNull('phone')
            ->when($filters['cities'] ?? [], fn (Builder $q, array $cities) => $q->whereIn('city', $cities))
            ->when($filters['store_ids'] ?? [], fn (Builder $q, array $ids) => $q->whereExists(
                fn ($orders) => $orders->selectRaw('1')->from('orders')
                    ->whereColumn('orders.customer_phone_hash', 'customers.phone_hash')
                    ->where('orders.business_id', $businessId)
                    ->whereNull('orders.deleted_at')
                    ->whereIn('orders.store_id', $ids),
            ))
            ->when($filters['delivered'] ?? false, fn (Builder $q) => $q->where('delivered_orders_count', '>', 0))
            ->when(($filters['last_order'] ?? 'any') === 'within', fn (Builder $q) => $q->where('last_order_at', '>=', now()->subDays($days)))
            ->when(($filters['last_order'] ?? 'any') === 'before', fn (Builder $q) => $q->where('last_order_at', '<', now()->subDays($days)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Customer>
     */
    private function reachable(int $businessId, array $filters): Builder
    {
        return $this->customers($businessId, $filters)
            ->whereNot(fn (Builder $q) => $this->whereBlacklisted($q, $businessId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_optouts')
                ->whereColumn('customer_optouts.phone_hash', 'customers.phone_hash')
                ->where('customer_optouts.business_id', $businessId));
    }

    /**
     * @param  Builder<Customer>  $query
     */
    private function whereBlacklisted(Builder $query, int $businessId): void
    {
        $query->where('customers.is_blacklisted', true)
            ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('customer_blacklist_entries')
                ->whereColumn('customer_blacklist_entries.phone_hash', 'customers.phone_hash')
                ->where('customer_blacklist_entries.business_id', $businessId));
    }

    /**
     * @param  array<int, string>  $hashes
     * @param  callable(array<int, string>): array<int, string>  $lookup
     * @return array<string, int>
     */
    private function flagged(array $hashes, callable $lookup): array
    {
        $found = [];

        foreach (array_chunk($hashes, 500) as $chunk) {
            $found = [...$found, ...$lookup($chunk)];
        }

        return array_flip($found);
    }

    /**
     * PhoneNumber::format() keeps the last nine digits of anything, which
     * would turn a foreign number into a stranger's Moroccan one. A bulk
     * list is refused those instead. Excel also eats the leading 0.
     */
    private function moroccan(string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return preg_match('/^(?:(?:00)?2120?|0)?[5-7]\d{8}$/', $digits) === 1 ? PhoneNumber::format($digits) : null;
    }

    /**
     * @param  array<int, string|null>  $header
     * @return array<string, int>
     */
    private function columns(array $header): array
    {
        $columns = [];

        foreach ($header as $index => $label) {
            $label = mb_strtolower(trim((string) $label));

            foreach (self::HEADERS as $key => $names) {
                if (in_array($label, $names, true) && ! isset($columns[$key])) {
                    $columns[$key] = $index;
                }
            }
        }

        return $columns;
    }
}
