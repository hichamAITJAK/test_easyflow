<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person in a campaign (PRD 13.7). `status` is our side of the send;
 * once sent, the linked message knows whether it was delivered or read.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $business_id
 * @property string|null $name
 * @property string|null $phone
 * @property string $phone_hash
 * @property string|null $city
 * @property string $status
 * @property int|null $message_id
 * @property int|null $reply_message_id
 * @property string|null $clicked_button
 * @property Carbon|null $replied_at
 * @property Carbon|null $opted_out_at
 */
#[Fillable(['campaign_id', 'business_id', 'name', 'phone', 'phone_hash', 'city', 'status', 'message_id', 'reply_message_id', 'clicked_button', 'replied_at', 'opted_out_at'])]
#[Hidden(['name', 'phone', 'phone_hash'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppCampaignRecipient extends Model
{
    protected $table = 'whatsapp_campaign_recipients';

    public const PENDING = 'pending';

    /** Claimed by a sender; never picked up twice. */
    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** Opted out or blacklisted between launch and their turn. */
    public const SKIPPED = 'skipped';

    protected function casts(): array
    {
        return [
            'name' => 'encrypted',
            'phone' => 'encrypted',
            'replied_at' => 'datetime',
            'opted_out_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WhatsAppCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WhatsAppCampaign::class, 'campaign_id');
    }

    /** @return BelongsTo<WhatsAppMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'message_id');
    }

    /** @return BelongsTo<WhatsAppMessage, $this> */
    public function reply(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'reply_message_id');
    }
}
