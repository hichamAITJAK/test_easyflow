<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppMessageStatus;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use Illuminate\Database\Eloquent\Builder;

/**
 * A campaign's numbers (PRD 13.7), counted live from its recipients and
 * the messages they were sent.
 */
class WhatsAppCampaignStats
{
    public const VIEWS = ['all', 'replied', 'failed', 'opted_out', 'pending'];

    private const EMPTY = ['pending' => 0, 'sent' => 0, 'delivered' => 0, 'read' => 0, 'replied' => 0, 'failed' => 0, 'skipped' => 0, 'opted_out' => 0];

    /**
     * @param  array<int, int>  $campaignIds
     * @return array<int, array{pending: int, sent: int, delivered: int, read: int, replied: int, failed: int, skipped: int, opted_out: int}>
     */
    public function funnels(array $campaignIds): array
    {
        $failed = WhatsAppMessageStatus::FAILED->value;
        $delivered = WhatsAppMessageStatus::DELIVERED->value;
        $read = WhatsAppMessageStatus::READ->value;

        $rows = WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->toBase()
            ->from('whatsapp_campaign_recipients as r')
            ->leftJoin('whatsapp_messages as m', 'm.id', '=', 'r.message_id')
            ->whereIn('r.campaign_id', $campaignIds)
            ->groupBy('r.campaign_id')
            ->selectRaw("r.campaign_id,
                sum(case when r.status in ('pending', 'sending') then 1 else 0 end) as pending,
                sum(case when r.status = 'sent' and (m.status is null or m.status <> ?) then 1 else 0 end) as sent,
                sum(case when r.status = 'sent' and m.status in (?, ?) then 1 else 0 end) as delivered,
                sum(case when r.status = 'sent' and m.status = ? then 1 else 0 end) as `read`,
                sum(case when r.replied_at is not null then 1 else 0 end) as replied,
                sum(case when r.status = 'failed' or (r.status = 'sent' and m.status = ?) then 1 else 0 end) as failed,
                sum(case when r.status = 'skipped' then 1 else 0 end) as skipped,
                sum(case when r.opted_out_at is not null then 1 else 0 end) as opted_out", [$failed, $delivered, $read, $read, $failed])
            ->get();

        $funnels = array_fill_keys($campaignIds, self::EMPTY);

        foreach ($rows as $row) {
            foreach (array_keys(self::EMPTY) as $key) {
                $funnels[(int) $row->campaign_id][$key] = (int) $row->{$key};
            }
        }

        return $funnels;
    }

    /**
     * Taps per button, in the template's order; buttons nobody tapped are
     * listed too.
     *
     * @return array<int, array{text: string, count: int}>
     */
    public function clicks(WhatsAppCampaign $campaign): array
    {
        $counts = WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)
            ->whereNotNull('clicked_button')
            ->toBase()
            ->selectRaw('clicked_button, count(*) as aggregate')
            ->groupBy('clicked_button')
            ->pluck('aggregate', 'clicked_button')
            ->all();

        return collect($campaign->template->buttons ?? [])
            ->pluck('text')
            ->merge(array_keys($counts))
            ->filter()
            ->unique()
            ->map(fn (string $text): array => ['text' => $text, 'count' => (int) ($counts[$text] ?? 0)])
            ->values()
            ->all();
    }

    /**
     * @return Builder<WhatsAppCampaignRecipient>
     */
    public function recipients(WhatsAppCampaign $campaign, string $view): Builder
    {
        return WhatsAppCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->with(['message:id,status,error,sent_at', 'reply:id,body,type'])
            ->when($view === 'replied', fn (Builder $q) => $q->whereNotNull('replied_at'))
            ->when($view === 'opted_out', fn (Builder $q) => $q->whereNotNull('opted_out_at'))
            ->when($view === 'pending', fn (Builder $q) => $q->whereIn('status', [WhatsAppCampaignRecipient::PENDING, WhatsAppCampaignRecipient::SENDING]))
            ->when($view === 'failed', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('status', WhatsAppCampaignRecipient::FAILED)
                ->orWhere(fn (Builder $q) => $q
                    ->where('status', WhatsAppCampaignRecipient::SENT)
                    ->whereHas('message', fn (Builder $m) => $m->where('status', WhatsAppMessageStatus::FAILED)))))
            ->orderBy('id');
    }
}
