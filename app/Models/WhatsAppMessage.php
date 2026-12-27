<?php

namespace App\Models;

use App\Enums\WhatsAppMessageStatus;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One WhatsApp message, outbound or inbound (PRD 13.8). The customer's
 * phone is encrypted like every other PII column; the hash lets an
 * inbound free-text reply find the customer's latest open order.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property int|null $order_id
 * @property int|null $template_id
 * @property int|null $automation_id
 * @property int|null $campaign_id
 * @property string $direction
 * @property string $customer_phone
 * @property string $customer_phone_hash
 * @property string $type
 * @property string|null $body
 * @property string|null $button_payload
 * @property string|null $meta_message_id
 * @property string|null $reply_to_meta_message_id
 * @property string|null $conversation_id
 * @property WhatsAppMessageStatus $status
 * @property string|null $error
 * @property string|null $billing_category how Meta priced it: utility, marketing or service
 * @property bool|null $billed null until Meta says
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'order_id', 'template_id', 'automation_id', 'campaign_id', 'direction', 'customer_phone', 'customer_phone_hash', 'type', 'body', 'button_payload', 'meta_message_id', 'reply_to_meta_message_id', 'conversation_id', 'status', 'error', 'billing_category', 'billed', 'sent_at', 'delivered_at', 'read_at'])]
#[Hidden(['customer_phone'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    public const OUTBOUND = 'out';

    public const INBOUND = 'in';

    protected function casts(): array
    {
        return [
            'customer_phone' => 'encrypted',
            'status' => WhatsAppMessageStatus::class,
            'billed' => 'boolean',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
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

    /** @return BelongsTo<WhatsAppTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'template_id');
    }

    /** @return BelongsTo<WhatsAppAutomation, $this> */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAutomation::class, 'automation_id');
    }
}
