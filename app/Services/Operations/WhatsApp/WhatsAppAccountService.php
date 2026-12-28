<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\Business;
use App\Models\Store;
use App\Models\WhatsAppAccount;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Linking and unlinking numbers (PRD 13.3, UC-W1).
 */
class WhatsAppAccountService
{
    public function __construct(private readonly WhatsAppRecipes $recipes) {}

    /**
     * Finish Embedded Signup: the browser hands us the one-time code plus
     * the WABA and phone number ids Meta posted to it. We exchange the
     * code for the business's token, subscribe our app to the WABA's
     * webhooks and register the number for the Cloud API.
     *
     * @throws RequestException|ConnectionException
     */
    public function link(Business $business, string $code, string $wabaId, string $phoneNumberId): WhatsAppAccount
    {
        $token = (new WhatsAppCloudClient)->exchangeCode($code)['access_token'];

        if ($token === '') {
            throw new \RuntimeException('Meta returned no access token.');
        }

        return $this->linkWithToken($business, $wabaId, $phoneNumberId, $token);
    }

    /**
     * Link with a token already in hand (a System User token pasted by a
     * developer, or the result of the code exchange above).
     *
     * @throws RequestException|ConnectionException
     */
    public function linkWithToken(Business $business, string $wabaId, string $phoneNumberId, string $token): WhatsAppAccount
    {
        $client = WhatsAppCloudClient::forToken($token);

        $client->subscribeApp($wabaId);

        try {
            $client->registerPhone($phoneNumberId, (string) random_int(100000, 999999));
        } catch (RequestException $e) {
            // Already registered answers with an error we can live with.
            if ($e->response->status() >= 500) {
                throw $e;
            }
        }

        $info = $client->phoneNumber($phoneNumberId);

        return DB::transaction(function () use ($business, $wabaId, $phoneNumberId, $token, $info): WhatsAppAccount {
            $account = WhatsAppAccount::withoutGlobalScopes()->updateOrCreate(
                ['business_id' => $business->id, 'phone_number_id' => $phoneNumberId],
                [
                    'waba_id' => $wabaId,
                    'display_phone_number' => $info['display_phone_number'] ?? null,
                    'verified_name' => $info['verified_name'] ?? null,
                    'access_token' => $token,
                    'status' => 'active',
                    'quality_rating' => $info['quality_rating'] ?? null,
                    'messaging_tier' => $info['messaging_limit_tier'] ?? null,
                    // Linking the default number again keeps it the default.
                    'is_default' => ! WhatsAppAccount::withoutGlobalScopes()
                        ->where('business_id', $business->id)
                        ->where('phone_number_id', '!=', $phoneNumberId)
                        ->where('is_default', true)
                        ->exists(),
                    'last_synced_at' => now(),
                ],
            );

            $this->recipes->install($account);

            return $account;
        });
    }

    /**
     * Swap an expired or revoked token. Both calls must pass with the new
     * one before it is kept, so a wrong paste never breaks a working
     * number; subscribing again covers a token from another app user.
     *
     * @throws RequestException|ConnectionException
     */
    public function replaceToken(WhatsAppAccount $account, string $token): WhatsAppAccount
    {
        $client = WhatsAppCloudClient::forToken($token);
        $client->phoneNumber($account->phone_number_id);
        $client->subscribeApp($account->waba_id);

        $account->update(['access_token' => $token, 'status' => 'active']);

        return $this->refresh($account);
    }

    /**
     * Re-read the number's quality rating and tier from Meta (PRD 13.3:
     * the UI surfaces both). Quietly keeps the old values when Meta is
     * unreachable.
     */
    public function refresh(WhatsAppAccount $account): WhatsAppAccount
    {
        try {
            $info = WhatsAppCloudClient::forToken($account->access_token)->phoneNumber($account->phone_number_id);

            $account->forceFill([
                'display_phone_number' => $info['display_phone_number'] ?? $account->display_phone_number,
                'verified_name' => $info['verified_name'] ?? $account->verified_name,
                'quality_rating' => $info['quality_rating'] ?? $account->quality_rating,
                'messaging_tier' => $info['messaging_limit_tier'] ?? $account->messaging_tier,
                'status' => 'active',
                'last_synced_at' => now(),
            ])->save();
        } catch (RequestException $e) {
            if (in_array($e->response->status(), [401, 403], true)) {
                $account->forceFill(['status' => 'token_invalid', 'last_synced_at' => now()])->save();
            }
        } catch (Throwable) {
            // Network: keep what we have.
        }

        return $account;
    }

    /**
     * Make this the business's default number: the one stores with no
     * assignment send from (PRD 13.3).
     */
    public function makeDefault(WhatsAppAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            WhatsAppAccount::withoutGlobalScopes()
                ->where('business_id', $account->business_id)
                ->whereKeyNot($account->id)
                ->update(['is_default' => false]);

            $account->forceFill(['is_default' => true])->save();
        });
    }

    /**
     * Assign stores to this number. A store sends from one number only,
     * so a store named here is taken away from any other number.
     *
     * @param  array<int, int>  $storeIds
     */
    public function assignStores(WhatsAppAccount $account, array $storeIds): void
    {
        DB::transaction(function () use ($account, $storeIds): void {
            DB::table('store_whatsapp_account')
                ->whereIn('store_id', $storeIds)
                ->where('whatsapp_account_id', '!=', $account->id)
                ->delete();

            $account->stores()->sync($storeIds);
        });
    }

    /**
     * The number one store sends from; null leaves it to the default one.
     */
    public function assignNumber(Store $store, ?WhatsAppAccount $account): void
    {
        if ($account === null) {
            DB::table('store_whatsapp_account')->where('store_id', $store->id)->delete();

            return;
        }

        DB::table('store_whatsapp_account')->updateOrInsert(
            ['store_id' => $store->id],
            ['whatsapp_account_id' => $account->id, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /**
     * Unlink: every automation bound to the number is disabled first (the
     * UI listed them in the confirmation dialog), then the row goes, with
     * its templates, store assignments and message log following by
     * cascade. If it was the default, the oldest remaining number takes
     * over so stores never lose their sender silently.
     */
    public function unlink(WhatsAppAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            $account->automations()->withoutGlobalScopes()->update(['is_active' => false]);
            $wasDefault = $account->is_default;
            $businessId = $account->business_id;
            // The rows go by cascade; the customers' files would stay behind.
            $files = $account->messages()->withoutGlobalScopes()->whereNotNull('media_path')->pluck('media_path')->all();
            $account->delete();
            DB::afterCommit(fn () => app(WhatsAppMediaStore::class)->delete(array_values($files)));

            if ($wasDefault) {
                WhatsAppAccount::withoutGlobalScopes()
                    ->where('business_id', $businessId)
                    ->orderBy('id')
                    ->limit(1)
                    ->update(['is_default' => true]);
            }
        });
    }
}
