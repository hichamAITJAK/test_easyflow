<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A run waiting for its time (PRD 13.6): resume at `node_id` from `run_at`.
 *
 * @property int $id
 * @property int $business_id
 * @property int $automation_id
 * @property int $order_id
 * @property int $run_id
 * @property string $node_id
 * @property Carbon $run_at
 * @property string $status
 */
#[Fillable(['business_id', 'automation_id', 'order_id', 'run_id', 'node_id', 'run_at', 'status'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppScheduledStep extends Model
{
    public const PENDING = 'pending';

    /** Claimed by the scheduler, its job is on the queue. */
    public const QUEUED = 'queued';

    public const DONE = 'done';

    protected $table = 'whatsapp_scheduled_steps';

    protected function casts(): array
    {
        return ['run_at' => 'datetime'];
    }
}
