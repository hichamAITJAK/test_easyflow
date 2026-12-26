<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A phone that asked to stop receiving campaigns (PRD 13.7). Order
 * messages are not affected. Keyed by phone, not customer, so it also
 * covers numbers that only ever came from an uploaded file.
 *
 * @property int $id
 * @property int $business_id
 * @property string $phone_hash
 * @property string|null $phone
 * @property string $source
 * @property Carbon $opted_out_at
 */
#[Fillable(['business_id', 'phone_hash', 'phone', 'source', 'opted_out_at'])]
#[Hidden(['phone', 'phone_hash'])]
#[ScopedBy([BusinessScope::class])]
class CustomerOptout extends Model
{
    /** They wrote STOP, or tapped a button saying it. */
    public const SOURCE_REPLY = 'reply';

    /** They turned the business's offers off inside WhatsApp. */
    public const SOURCE_META = 'meta';

    protected function casts(): array
    {
        return [
            'phone' => 'encrypted',
            'opted_out_at' => 'datetime',
        ];
    }
}
