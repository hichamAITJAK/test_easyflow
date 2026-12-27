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
 * A WhatsApp customer waiting for a person.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property int|null $order_id
 * @property string $customer_phone
 * @property string $customer_phone_hash
 * @property string $reason
 * @property string|null $automation_name
 * @property string|null $message
 * @property Carbon|null $pauses_until
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'order_id', 'customer_phone', 'customer_phone_hash', 'reason', 'automation_name', 'message', 'pauses_until', 'resolved_at', 'resolved_by'])]
#[Hidden(['customer_phone', 'customer_phone_hash', 'message'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppAlert extends Model
{
    protected $table = 'whatsapp_alerts';

    protected function casts(): array
    {
        return [
            'customer_phone' => 'encrypted',
            'message' => 'encrypted',
            'pauses_until' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
