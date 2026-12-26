<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A WhatsApp Business number linked through Meta's Embedded Signup. The
 * business pays Meta directly for its conversations: this row only holds
 * what is needed to send on its behalf (PRD 13.1, 13.3).
 *
 * @property int $id
 * @property int $business_id
 * @property string $waba_id
 * @property string $phone_number_id
 * @property string|null $display_phone_number
 * @property string|null $verified_name
 * @property string $access_token
 * @property string $status
 * @property string|null $quality_rating
 * @property string|null $messaging_tier
 * @property bool $is_default
 * @property bool $auto_confirmation_enabled
 * @property int|null $confirmation_template_id
 * @property int|null $thank_you_template_id
 * @property string|null $quiet_start
 * @property string|null $quiet_end
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'waba_id', 'phone_number_id', 'display_phone_number', 'verified_name', 'access_token', 'status', 'quality_rating', 'messaging_tier', 'is_default', 'auto_confirmation_enabled', 'confirmation_template_id', 'thank_you_template_id', 'quiet_start', 'quiet_end', 'last_synced_at'])]
#[Hidden(['access_token'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppAccount extends Model
{
    protected $table = 'whatsapp_accounts';

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'is_default' => 'boolean',
            'auto_confirmation_enabled' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return HasMany<WhatsAppTemplate, $this> */
    public function templates(): HasMany
    {
        return $this->hasMany(WhatsAppTemplate::class, 'whatsapp_account_id');
    }

    /** @return HasMany<WhatsAppAutomation, $this> */
    public function automations(): HasMany
    {
        return $this->hasMany(WhatsAppAutomation::class, 'whatsapp_account_id');
    }

    /** @return HasMany<WhatsAppMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'whatsapp_account_id');
    }

    /**
     * The stores that send from this number (Phase 2); a store with no
     * assignment uses the business's default number.
     *
     * @return BelongsToMany<Store, $this>
     */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_whatsapp_account', 'whatsapp_account_id', 'store_id')->withTimestamps();
    }

    /** @return BelongsTo<WhatsAppTemplate, $this> */
    public function confirmationTemplate(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'confirmation_template_id');
    }

    /** @return BelongsTo<WhatsAppTemplate, $this> */
    public function thankYouTemplate(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'thank_you_template_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Meta's daily cap for business-initiated conversations at this tier
     * (PRD 13.3); null when Meta has not told us yet.
     */
    public function dailyConversationLimit(): ?int
    {
        return match ($this->messaging_tier) {
            'TIER_50' => 50,
            'TIER_250' => 250,
            'TIER_1K' => 1000,
            'TIER_2K' => 2000,
            'TIER_10K' => 10000,
            'TIER_100K' => 100000,
            'TIER_UNLIMITED' => PHP_INT_MAX,
            default => null,
        };
    }
}
