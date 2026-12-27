<?php

namespace App\Models;

use App\Enums\WhatsAppTemplateCategory;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Meta message template (PRD 13.4). The body uses named variables such
 * as {{customer_name}}; WhatsAppTemplateService turns them into Meta's
 * positional {{1}}, {{2}}... when submitting and when sending.
 *
 * @property int $id
 * @property int $business_id
 * @property int $whatsapp_account_id
 * @property string $name
 * @property string $language
 * @property WhatsAppTemplateCategory $category
 * @property string|null $header_type
 * @property string|null $header_text
 * @property string $body
 * @property string|null $footer
 * @property array<int, array{type: string, text: string, payload?: string}>|null $buttons
 * @property string|null $meta_template_id
 * @property WhatsAppTemplateStatus $status
 * @property string|null $rejection_reason
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'whatsapp_account_id', 'name', 'language', 'category', 'header_type', 'header_text', 'body', 'footer', 'buttons', 'meta_template_id', 'status', 'rejection_reason', 'submitted_at', 'reviewed_at', 'paused_at'])]
#[ScopedBy([BusinessScope::class])]
class WhatsAppTemplate extends Model
{
    protected $table = 'whatsapp_templates';

    /** The variables a template body may use, in the order Meta numbers them. */
    public const VARIABLES = ['customer_name', 'product', 'qty', 'total', 'store_name', 'order_reference', 'city', 'courier', 'tracking_number'];

    /** Button payloads the auto-confirmation flow understands (PRD 13.5). */
    public const BUTTON_CONFIRM = 'confirm';

    public const BUTTON_EDIT = 'edit';

    public const BUTTON_CANCEL = 'cancel';

    protected function casts(): array
    {
        return [
            'category' => WhatsAppTemplateCategory::class,
            'status' => WhatsAppTemplateStatus::class,
            'buttons' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'paused_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<WhatsAppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    public function isApproved(): bool
    {
        return $this->status === WhatsAppTemplateStatus::APPROVED;
    }

    /**
     * What Meta's verdict changes here. An approval does not lift a pause
     * the business set; any other verdict replaces it.
     *
     * @return array{status: WhatsAppTemplateStatus, paused_at: Carbon|null}
     */
    public function verdict(WhatsAppTemplateStatus $status): array
    {
        $paused = $this->paused_at !== null && $status === WhatsAppTemplateStatus::APPROVED;

        return [
            'status' => $paused ? WhatsAppTemplateStatus::PAUSED : $status,
            'paused_at' => $paused ? $this->paused_at : null,
        ];
    }

    /**
     * The named variables the body uses, in order of first appearance.
     *
     * @return array<int, string>
     */
    public function bodyVariables(): array
    {
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $this->body, $matches);

        return array_values(array_unique(array_filter(
            $matches[1],
            fn (string $name): bool => in_array($name, self::VARIABLES, true),
        )));
    }

    /** True when any quick-reply button carries one of the confirmation payloads. */
    public function hasConfirmationButtons(): bool
    {
        $payloads = array_column($this->buttons ?? [], 'payload');

        return in_array(self::BUTTON_CONFIRM, $payloads, true);
    }
}
