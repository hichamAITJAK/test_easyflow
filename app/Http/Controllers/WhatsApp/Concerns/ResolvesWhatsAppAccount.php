<?php

namespace App\Http\Controllers\WhatsApp\Concerns;

use App\Models\WhatsAppAccount;
use App\Services\Operations\WhatsApp\WhatsAppAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * What every page of the WhatsApp section needs: the number being worked
 * on, and the others for the switcher.
 */
trait ResolvesWhatsAppAccount
{
    /**
     * Every linked number, default first, with its store assignments.
     *
     * @return Collection<int, WhatsAppAccount>
     */
    private function accounts(Request $request): Collection
    {
        return WhatsAppAccount::where('business_id', $request->user()->business_id)
            ->with('stores:id,name')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    /**
     * The number the templates and automations pages work on: the one in
     * `?account=`, else the default. Every page lists the others so the
     * user can switch.
     */
    private function account(Request $request): ?WhatsAppAccount
    {
        $query = WhatsAppAccount::where('business_id', $request->user()->business_id);

        $account = ($request->integer('account') ? (clone $query)->whereKey($request->integer('account'))->first() : null)
            ?? $query->orderByDesc('is_default')->orderBy('id')->first();

        // Quality and tier change on Meta's side; a page load older than
        // an hour re-reads them.
        if ($account && ($account->last_synced_at === null || $account->last_synced_at->lt(now()->subHour()))) {
            $account = app(WhatsAppAccountService::class)->refresh($account);
        }

        return $account;
    }

    /**
     * The numbers the layout's switcher offers.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function switcher(Request $request): Collection
    {
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $this->accounts($request)->map(fn (WhatsAppAccount $a): array => [
            'id' => $a->id,
            'display_phone_number' => $a->display_phone_number,
            'verified_name' => $a->verified_name,
            'is_default' => $a->is_default,
        ]);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function accountPayload(?WhatsAppAccount $account): ?array
    {
        if ($account === null) {
            return null;
        }

        $limit = $account->dailyConversationLimit();

        return [
            'id' => $account->id,
            'display_phone_number' => $account->display_phone_number,
            'verified_name' => $account->verified_name,
            'is_default' => $account->is_default,
            'status' => $account->status,
            'quality_rating' => $account->quality_rating,
            'messaging_tier' => $account->messaging_tier,
            'daily_limit' => $limit === PHP_INT_MAX ? null : $limit,
            'auto_confirmation_enabled' => $account->auto_confirmation_enabled,
            'confirmation_template_id' => $account->confirmation_template_id,
            'thank_you_template_id' => $account->thank_you_template_id,
            'quiet_start' => $account->quiet_start,
            'quiet_end' => $account->quiet_end,
            'last_synced_at' => $account->last_synced_at?->toISOString(),
            'created_at' => $account->created_at?->toISOString(),
        ];
    }
}
