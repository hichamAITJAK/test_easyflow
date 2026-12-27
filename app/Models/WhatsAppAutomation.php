<?php

namespace App\Models;

use App\Enums\WhatsAppAutomationTrigger;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A "when X happens, send template Y" rule (PRD 13.6). The flow is stored
 * as a graph ({nodes, edges}) even for the linear quick form, so the
 * canvas opens the same rows. The `trigger` column duplicates the
 * trigger node's type so the runner can select by it without parsing JSON.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property string $name
 * @property string|null $recipe
 * @property WhatsAppAutomationTrigger $trigger
 * @property array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>} $flow
 * @property bool $is_active
 * @property int $sent_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'name', 'recipe', 'trigger', 'flow', 'is_active', 'sent_count'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppAutomation extends Model
{
    protected $table = 'whatsapp_automations';

    protected function casts(): array
    {
        return [
            'trigger' => WhatsAppAutomationTrigger::class,
            'flow' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<WhatsAppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    /**
     * Build the linear graph the quick form describes:
     * trigger → (optional store condition) → send template.
     *
     * @param  array<int, int>|null  $storeIds
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}
     */
    public static function linearFlow(WhatsAppAutomationTrigger $trigger, int $templateId, ?array $storeIds = null): array
    {
        $nodes = [['id' => 'trigger', 'type' => 'trigger', 'data' => ['trigger' => $trigger->value]]];
        $edges = [];
        $previous = 'trigger';

        if ($storeIds) {
            $nodes[] = ['id' => 'condition', 'type' => 'condition', 'data' => [
                // Outer array = OR, inner = AND (PRD 13.6).
                'groups' => [[['field' => 'store_id', 'op' => 'in', 'value' => array_values($storeIds)]]],
            ]];
            $edges[] = ['id' => 'e-trigger-condition', 'source' => 'trigger', 'target' => 'condition'];
            $previous = 'condition';
            $edges[] = ['id' => 'e-condition-action', 'source' => 'condition', 'target' => 'action', 'sourceHandle' => 'true'];
        } else {
            $edges[] = ['id' => 'e-trigger-action', 'source' => 'trigger', 'target' => 'action'];
        }

        $nodes[] = ['id' => 'action', 'type' => 'action', 'data' => ['action' => 'send_template', 'template_id' => $templateId]];

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * @return array{id: string, type: string, data: array<string, mixed>}|null
     */
    public function node(string $id): ?array
    {
        foreach ($this->flow['nodes'] ?? [] as $node) {
            if (($node['id'] ?? null) === $id) {
                return ['id' => $id, 'type' => (string) ($node['type'] ?? ''), 'data' => $node['data'] ?? []];
            }
        }

        return null;
    }

    public function triggerNodeId(): ?string
    {
        foreach ($this->flow['nodes'] ?? [] as $node) {
            if (($node['type'] ?? null) === 'trigger') {
                return (string) $node['id'];
            }
        }

        return null;
    }

    /**
     * The step after this one; a condition has one per branch
     * ('true' / 'false'). Flows saved before the canvas kept the branch
     * in the edge's `label`.
     */
    public function nextNodeId(string $id, ?string $branch = null): ?string
    {
        foreach ($this->flow['edges'] ?? [] as $edge) {
            if (($edge['source'] ?? null) === $id && ($edge['sourceHandle'] ?? $edge['label'] ?? null) === $branch) {
                return (string) $edge['target'];
            }
        }

        return null;
    }

    /** Whether the flow asks how many orders the customer already received. */
    public function isForReturningCustomers(): bool
    {
        foreach ($this->flow['nodes'] ?? [] as $node) {
            foreach ($node['data']['groups'] ?? [] as $group) {
                if (in_array('delivered_orders', array_column($group, 'field'), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Every template the flow sends.
     *
     * @return array<int, int>
     */
    public function templateIds(): array
    {
        $ids = [];

        foreach ($this->flow['nodes'] ?? [] as $node) {
            if (($node['data']['action'] ?? null) === 'send_template' && isset($node['data']['template_id'])) {
                $ids[] = (int) $node['data']['template_id'];
            }
        }

        return array_values(array_unique($ids));
    }
}
