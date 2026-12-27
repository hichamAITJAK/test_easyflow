<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One traversal of an automation, for an order or for a customer's
 * message with or without one (PRD 13.6: every traversal is logged for
 * debugging). Steps carry no customer data.
 *
 * @property int $id
 * @property int $business_id
 * @property int $automation_id
 * @property int|null $order_id
 * @property string|null $customer_phone_hash
 * @property string $status
 * @property array<int, array{at: string, node: string, type: string, result: string, detail: string|null}> $steps
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'automation_id', 'order_id', 'customer_phone_hash', 'status', 'steps', 'finished_at'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppAutomationRun extends Model
{
    public const RUNNING = 'running';

    public const WAITING = 'waiting';

    public const DONE = 'done';

    /** The order moved on during a wait, or the automation was switched off. */
    public const DROPPED = 'dropped';

    public const FAILED = 'failed';

    protected $table = 'whatsapp_automation_runs';

    protected function casts(): array
    {
        return ['steps' => 'array', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<WhatsAppAutomation, $this> */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAutomation::class, 'automation_id');
    }

    /** Append one line to the traversal log. */
    public function record(string $node, string $type, string $result, ?string $detail = null): void
    {
        $this->steps = [...$this->steps, [
            'at' => now()->toISOString(),
            'node' => $node,
            'type' => $type,
            'result' => $result,
            'detail' => $detail,
        ]];
        $this->save();
    }

    public function finish(string $status): void
    {
        $this->forceFill(['status' => $status, 'finished_at' => now()])->save();
    }
}
