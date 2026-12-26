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
 * as a graph ({nodes, edges}) even for the Phase 1 linear form, so the
 * Phase 2 canvas opens the same rows. The `trigger` column duplicates the
 * trigger node's type so the runner can select by it without parsing JSON.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property string $name
 * @property WhatsAppAutomationTrigger $trigger
 * @property array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>} $flow
 * @property bool $is_active
 * @property int $sent_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'name', 'trigger', 'flow', 'is_active', 'sent_count'])]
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
     * Build the linear graph the Phase 1 drawer form describes:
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
            $edges[] = ['id' => 'e-condition-action', 'source' => 'condition', 'target' => 'action', 'label' => 'true'];
        } else {
            $edges[] = ['id' => 'e-trigger-action', 'source' => 'trigger', 'target' => 'action'];
        }

        $nodes[] = ['id' => 'action', 'type' => 'action', 'data' => ['action' => 'send_template', 'template_id' => $templateId]];

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /** The template id of the first send_template action, if any. */
    public function templateId(): ?int
    {
        foreach ($this->flow['nodes'] ?? [] as $node) {
            if (($node['type'] ?? null) === 'action' && ($node['data']['action'] ?? null) === 'send_template') {
                return isset($node['data']['template_id']) ? (int) $node['data']['template_id'] : null;
            }
        }

        return null;
    }

    /**
     * Store ids the first condition node restricts to; null when unrestricted.
     *
     * @return array<int, int>|null
     */
    public function storeIds(): ?array
    {
        foreach ($this->flow['nodes'] ?? [] as $node) {
            if (($node['type'] ?? null) !== 'condition') {
                continue;
            }

            foreach ($node['data']['groups'] ?? [] as $group) {
                foreach ($group as $rule) {
                    if (($rule['field'] ?? null) === 'store_id' && is_array($rule['value'] ?? null)) {
                        return array_map('intval', $rule['value']);
                    }
                }
            }
        }

        return null;
    }
}
