<?php

namespace App\Models;

use App\Enums\WhatsAppCampaignStatus;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One bulk template send (PRD 13.7).
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property int|null $template_id
 * @property int|null $created_by_user_id
 * @property string $name
 * @property WhatsAppCampaignStatus $status
 * @property string|null $pause_reason
 * @property string $audience_type
 * @property array{cities?: array<int, string>, store_ids?: array<int, int>, delivered?: bool, last_order?: string, days?: int}|null $audience
 * @property array<string, array{source: string, text: string}>|null $variables
 * @property bool $respect_quiet_hours
 * @property int $recipients_count
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'template_id', 'created_by_user_id', 'name', 'status', 'pause_reason', 'audience_type', 'audience', 'variables', 'respect_quiet_hours', 'recipients_count', 'scheduled_at', 'started_at', 'finished_at'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppCampaign extends Model
{
    protected $table = 'whatsapp_campaigns';

    /** The merchant's own customers, picked with filters. */
    public const AUDIENCE_CUSTOMERS = 'customers';

    /** An uploaded CSV. */
    public const AUDIENCE_FILE = 'file';

    /** Where a template variable's value can come from. */
    public const SOURCES = ['first_name', 'city', 'last_product', 'last_store', 'text'];

    public const PAUSED_BY_USER = 'user';

    public const PAUSED_NUMBER = 'number';

    public const PAUSED_TEMPLATE = 'template';

    public const PAUSED_ERRORS = 'errors';

    protected function casts(): array
    {
        return [
            'status' => WhatsAppCampaignStatus::class,
            'audience' => 'array',
            'variables' => 'array',
            'respect_quiet_hours' => 'boolean',
            'recipients_count' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WhatsAppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    /** @return BelongsTo<WhatsAppTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'template_id');
    }

    /** @return HasMany<WhatsAppCampaignRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(WhatsAppCampaignRecipient::class, 'campaign_id');
    }
}
