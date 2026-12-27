<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppCampaignStatus;
use App\Enums\WhatsAppMessageStatus;
use App\Models\CustomerBlacklistEntry;
use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppCampaignRecipient;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends campaigns (PRD 13.7), a little every minute: due ones start, and
 * the running ones take turns until the time is up. Meta's daily limit,
 * quiet hours, a pause and a late opt-out are all checked on the way.
 */
class WhatsAppCampaignSender
{
    /** What a number may send before Meta has told us its tier. */
    private const UNKNOWN_TIER = 250;

    /** Part of the daily limit campaigns leave free for order messages. */
    private const RESERVED = 0.1;

    /** How many messages a campaign sends before the next one's turn. */
    private const TURN = 10;

    /** Failures in a row that mean the number is the problem, not the customers. */
    private const MAX_FAILURES = 5;

    /** @var array<int, array<int, bool>> campaign id => the failures in a row: recipient id => safe to retry */
    private array $failures = [];

    public function __construct(
        private readonly WhatsAppCampaignAudience $audience,
        private readonly WhatsAppMessenger $messenger,
        private readonly WhatsAppOptoutService $optouts,
        private readonly WhatsAppClock $clock,
    ) {}

    /**
     * @return int messages attempted
     */
    public function run(int $seconds): int
    {
        $deadline = microtime(true) + $seconds;
        $attempted = 0;
        $this->failures = [];

        $this->startDue();
        $this->closeInterrupted();

        $ids = WhatsAppCampaign::withoutGlobalScopes()
            ->where('status', WhatsAppCampaignStatus::SENDING)
            ->orderBy('started_at')
            ->pluck('id')
            ->all();

        while ($ids !== []) {
            foreach ($ids as $key => $id) {
                try {
                    [$sent, $more] = $this->turn((int) $id, $deadline);
                } catch (Throwable $e) {
                    // One broken campaign must not hold up the others.
                    Log::error("WhatsApp campaign #{$id} stopped for this run: ".get_class($e));
                    [$sent, $more] = [0, false];
                }

                $attempted += $sent;

                if (! $more) {
                    unset($ids[$key]);
                }

                if (microtime(true) >= $deadline) {
                    return $attempted;
                }
            }
        }

        return $attempted;
    }

    /**
     * Scheduled to sending, with its audience frozen as of now. False when
     * something else already moved it.
     */
    public function start(WhatsAppCampaign $campaign): bool
    {
        return DB::transaction(function () use ($campaign): bool {
            $claimed = WhatsAppCampaign::withoutGlobalScopes()
                ->whereKey($campaign->id)
                ->where('status', WhatsAppCampaignStatus::SCHEDULED)
                ->update(['status' => WhatsAppCampaignStatus::SENDING, 'started_at' => now(), 'pause_reason' => null]);

            if ($claimed !== 1) {
                return false;
            }

            $campaign->refresh();

            if ($campaign->audience_type === WhatsAppCampaign::AUDIENCE_CUSTOMERS) {
                $campaign->update(['recipients_count' => $this->audience->materialize($campaign)]);
            }

            return true;
        });
    }

    /**
     * Meta counts the different people a business writes to first, over a
     * moving 24 hours, for all its numbers together.
     */
    public function reachedToday(WhatsAppAccount $account): int
    {
        return WhatsAppMessage::withoutGlobalScopes()
            ->whereIn('whatsapp_account_id', WhatsAppAccount::withoutGlobalScopes()
                ->where('business_id', $account->business_id)
                ->where('waba_id', $account->waba_id)
                ->select('id'))
            ->where('direction', WhatsAppMessage::OUTBOUND)
            ->where('type', 'template')
            ->where('status', '!=', WhatsAppMessageStatus::FAILED)
            ->where('created_at', '>', now()->subDay())
            ->distinct()
            ->count('customer_phone_hash');
    }

    /**
     * What campaigns may still send today.
     *
     * @return array{per_day: int|null, left: int|null, known: bool} null = no limit
     */
    public function capacity(WhatsAppAccount $account): array
    {
        $limit = $account->dailyConversationLimit();

        if ($limit === PHP_INT_MAX) {
            return ['per_day' => null, 'left' => null, 'known' => true];
        }

        $perDay = (int) floor(($limit ?? self::UNKNOWN_TIER) * (1 - self::RESERVED));

        return ['per_day' => $perDay, 'left' => max(0, $perDay - $this->reachedToday($account)), 'known' => $limit !== null];
    }

    /**
     * Why a running campaign is not sending right now.
     *
     * @return array{reason: string, until: string|null}|null
     */
    public function holding(WhatsAppCampaign $campaign, WhatsAppAccount $account): ?array
    {
        if ($campaign->status !== WhatsAppCampaignStatus::SENDING) {
            return null;
        }

        $quiet = $campaign->respect_quiet_hours ? $this->clock->quietUntil($account) : null;

        return match (true) {
            $quiet !== null => ['reason' => 'quiet_hours', 'until' => $quiet->toISOString()],
            $this->capacity($account)['left'] === 0 => ['reason' => 'daily_limit', 'until' => null],
            default => null,
        };
    }

    private function startDue(): void
    {
        WhatsAppCampaign::withoutGlobalScopes()
            ->where('status', WhatsAppCampaignStatus::SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->get()
            ->each(function (WhatsAppCampaign $campaign): void {
                try {
                    $this->start($campaign);
                } catch (Throwable $e) {
                    Log::error("WhatsApp campaign #{$campaign->id} could not start: ".get_class($e));
                }
            });
    }

    /**
     * A sender that died mid-message leaves a claimed row behind. It may
     * have gone out, so it is closed, never sent again.
     */
    private function closeInterrupted(): void
    {
        WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->where('status', WhatsAppCampaignRecipient::SENDING)
            ->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => WhatsAppCampaignRecipient::FAILED]);
    }

    /**
     * @return array{0: int, 1: bool} attempts, and whether it can go on in this run
     */
    private function turn(int $id, float $deadline): array
    {
        $campaign = WhatsAppCampaign::withoutGlobalScopes()->whereKey($id)->first();
        $account = $campaign === null ? null : WhatsAppAccount::withoutGlobalScopes()->whereKey($campaign->whatsapp_account_id)->first();

        if ($campaign === null || $account === null || $campaign->status !== WhatsAppCampaignStatus::SENDING) {
            return [0, false];
        }

        if (! $account->isActive()) {
            return $this->pause($campaign, WhatsAppCampaign::PAUSED_NUMBER);
        }

        $template = WhatsAppTemplate::withoutGlobalScopes()->whereKey($campaign->template_id)->first();

        if ($template === null || ! $template->isApproved()) {
            return $this->pause($campaign, WhatsAppCampaign::PAUSED_TEMPLATE);
        }

        if ($campaign->respect_quiet_hours && $this->clock->quietUntil($account) !== null) {
            return [0, false];
        }

        $left = $this->capacity($account)['left'];
        $recipients = WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)
            ->where('status', WhatsAppCampaignRecipient::PENDING)
            ->orderBy('id')
            ->limit(min(self::TURN, $left ?? self::TURN))
            ->get();

        if ($recipients->isEmpty()) {
            if ($left !== 0) {
                $this->finishIfComplete($campaign);
            }

            return [0, false];
        }

        $sent = 0;

        foreach ($recipients as $recipient) {
            if (microtime(true) >= $deadline || ! $this->stillSending($campaign)) {
                return [$sent, false];
            }

            if (! $this->claim($recipient)) {
                continue;
            }

            if ($this->unreachable($recipient)) {
                $recipient->update(['status' => WhatsAppCampaignRecipient::SKIPPED]);

                continue;
            }

            $message = $this->messenger->sendCampaign($account, $template, $campaign, (string) $recipient->phone, $this->valuesFor($campaign, $template, $recipient));
            $failed = $message->status === WhatsAppMessageStatus::FAILED;
            $recipient->update([
                'message_id' => $message->id,
                'status' => $failed ? WhatsAppCampaignRecipient::FAILED : WhatsAppCampaignRecipient::SENT,
            ]);
            $sent++;

            if (! $failed) {
                $this->failures[$campaign->id] = [];

                continue;
            }

            // When Meta answered with a refusal nothing was sent, so these
            // people can be tried again after a resume. A timeout may have
            // gone through and is left as failed.
            $this->failures[$campaign->id][$recipient->id] = str_starts_with((string) $message->error, 'HTTP request returned');

            if (count($this->failures[$campaign->id]) >= self::MAX_FAILURES) {
                WhatsAppCampaignRecipient::withoutGlobalScopes()
                    ->whereKey(array_keys(array_filter($this->failures[$campaign->id])))
                    ->update(['status' => WhatsAppCampaignRecipient::PENDING]);

                $this->pause($campaign, WhatsAppCampaign::PAUSED_ERRORS);

                return [$sent, false];
            }
        }

        $this->finishIfComplete($campaign);

        return [$sent, true];
    }

    private function claim(WhatsAppCampaignRecipient $recipient): bool
    {
        return WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->whereKey($recipient->id)
            ->where('status', WhatsAppCampaignRecipient::PENDING)
            ->update(['status' => WhatsAppCampaignRecipient::SENDING]) === 1;
    }

    /** They may have opted out or been blacklisted since the launch. */
    private function unreachable(WhatsAppCampaignRecipient $recipient): bool
    {
        return blank($recipient->phone)
            || $this->optouts->has($recipient->business_id, $recipient->phone_hash)
            || CustomerBlacklistEntry::withoutGlobalScopes()
                ->where('business_id', $recipient->business_id)
                ->where('phone_hash', $recipient->phone_hash)
                ->exists();
    }

    /** Read again before each message, so a pause acts at once. */
    private function stillSending(WhatsAppCampaign $campaign): bool
    {
        return WhatsAppCampaign::withoutGlobalScopes()
            ->whereKey($campaign->id)
            ->where('status', WhatsAppCampaignStatus::SENDING)
            ->exists();
    }

    /**
     * @return array{0: int, 1: bool}
     */
    private function pause(WhatsAppCampaign $campaign, string $reason): array
    {
        WhatsAppCampaign::withoutGlobalScopes()
            ->whereKey($campaign->id)
            ->where('status', WhatsAppCampaignStatus::SENDING)
            ->update(['status' => WhatsAppCampaignStatus::PAUSED, 'pause_reason' => $reason]);

        return [0, false];
    }

    private function finishIfComplete(WhatsAppCampaign $campaign): void
    {
        $waiting = WhatsAppCampaignRecipient::withoutGlobalScopes()
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [WhatsAppCampaignRecipient::PENDING, WhatsAppCampaignRecipient::SENDING])
            ->exists();

        if (! $waiting) {
            WhatsAppCampaign::withoutGlobalScopes()
                ->whereKey($campaign->id)
                ->where('status', WhatsAppCampaignStatus::SENDING)
                ->update(['status' => WhatsAppCampaignStatus::DONE, 'finished_at' => now()]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function valuesFor(WhatsAppCampaign $campaign, WhatsAppTemplate $template, WhatsAppCampaignRecipient $recipient): array
    {
        $values = [];
        $order = false;

        foreach ($template->bodyVariables() as $variable) {
            $rule = $campaign->variables[$variable] ?? ['source' => 'text', 'text' => ''];

            if ($order === false && in_array($rule['source'], ['last_product', 'last_store'], true)) {
                $order = Order::withoutGlobalScope(BusinessScope::class)
                    ->where('business_id', $recipient->business_id)
                    ->where('customer_phone_hash', $recipient->phone_hash)
                    ->with(['items', 'store'])
                    ->latest('ordered_at')
                    ->latest('id')
                    ->first();
            }

            $value = match ($rule['source']) {
                'first_name' => Str::of((string) $recipient->name)->trim()->explode(' ')->first(),
                'city' => $recipient->city,
                'last_product' => $order ? $order->items->first()?->product_name_snapshot : null,
                'last_store' => $order ? $order->store?->name : null,
                default => null,
            };

            $values[$variable] = filled($value) ? (string) $value : $rule['text'];
        }

        return $values;
    }
}
