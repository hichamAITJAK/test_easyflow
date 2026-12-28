<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One customer's conversation with one of the business's numbers
 * (PRD 13.12). Read and answered by the team together: `unread_count`
 * is the team's, not one person's.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property string $customer_phone
 * @property string $customer_phone_hash always on the local spelling (06…)
 * @property string|null $customer_name
 * @property int|null $order_id
 * @property int|null $last_message_id
 * @property Carbon|null $last_message_at
 * @property Carbon|null $last_inbound_at
 * @property int $unread_count
 * @property Carbon|null $bot_paused_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WhatsAppMessage|null $lastMessage
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'customer_phone', 'customer_phone_hash', 'customer_name', 'order_id', 'last_message_id', 'last_message_at', 'last_inbound_at', 'unread_count', 'bot_paused_until'])]
#[Hidden(['customer_phone', 'customer_phone_hash', 'customer_name'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppChat extends Model
{
    protected $table = 'whatsapp_chats';

    /** Meta takes free text this long after the customer's last message. */
    public const WINDOW_HOURS = 24;

    protected function casts(): array
    {
        return [
            'customer_phone' => 'encrypted',
            'customer_name' => 'encrypted',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'unread_count' => 'integer',
            'bot_paused_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<WhatsAppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<WhatsAppMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'chat_id');
    }

    /** @return BelongsTo<WhatsAppMessage, $this> */
    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'last_message_id');
    }

    /** Until when a free text may be sent; null when it may not. */
    public function windowUntil(): ?CarbonInterface
    {
        $until = $this->last_inbound_at?->copy()->addHours(self::WINDOW_HOURS);

        return $until?->isFuture() ? $until : null;
    }

    public function botPaused(): bool
    {
        return (bool) $this->bot_paused_until?->isFuture();
    }
}
