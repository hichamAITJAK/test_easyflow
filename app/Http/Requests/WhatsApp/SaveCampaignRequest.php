<?php

namespace App\Http\Requests\WhatsApp;

use App\Enums\WhatsAppTemplateCategory;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppTemplate;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * The campaign wizard. A draft only needs a name; launching needs the
 * whole thing.
 */
class SaveCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $launch = $this->launching();
        $businessId = $this->user()->business_id;

        return [
            'action' => ['required', Rule::in(['draft', 'launch'])],
            'whatsapp_account_id' => ['required', 'integer', Rule::exists('whatsapp_accounts', 'id')->where('business_id', $businessId)],
            'name' => ['required', 'string', 'max:120'],
            'template_id' => [
                $launch ? 'required' : 'nullable',
                'integer',
                Rule::exists('whatsapp_templates', 'id')
                    ->where('business_id', $businessId)
                    ->where('whatsapp_account_id', $this->integer('whatsapp_account_id'))
                    ->where('category', WhatsAppTemplateCategory::MARKETING->value)
                    ->where('status', WhatsAppTemplateStatus::APPROVED->value),
            ],
            'variables' => ['nullable', 'array'],
            'variables.*.source' => ['required', Rule::in(WhatsAppCampaign::SOURCES)],
            'variables.*.text' => ['nullable', 'string', 'max:200'],
            ...self::audienceRules($businessId),
            'respect_quiet_hours' => ['boolean'],
            'when' => ['required', Rule::in(['now', 'later'])],
            'scheduled_at' => [$launch && $this->input('when') === 'later' ? 'required' : 'nullable', 'date_format:Y-m-d\TH:i'],
        ];
    }

    /**
     * Shared with the live count.
     *
     * @return array<string, mixed>
     */
    public static function audienceRules(int $businessId): array
    {
        return [
            'audience_type' => ['required', Rule::in([WhatsAppCampaign::AUDIENCE_CUSTOMERS, WhatsAppCampaign::AUDIENCE_FILE])],
            'audience' => ['nullable', 'array'],
            'audience.cities' => ['nullable', 'array', 'max:200'],
            'audience.cities.*' => ['string', 'max:190'],
            'audience.store_ids' => ['nullable', 'array'],
            'audience.store_ids.*' => ['integer', Rule::exists('stores', 'id')->where('business_id', $businessId)],
            'audience.delivered' => ['nullable', 'boolean'],
            'audience.last_order' => ['nullable', Rule::in(['any', 'within', 'before'])],
            'audience.days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'file' => ['nullable', 'file', 'mimes:csv,txt', 'max:5120'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->launching() || $validator->errors()->isNotEmpty()) {
                return;
            }

            $template = WhatsAppTemplate::findOrFail($this->integer('template_id'));

            foreach ($template->bodyVariables() as $variable) {
                if (blank($this->input("variables.{$variable}.text"))) {
                    $validator->errors()->add("variables.{$variable}.text", __('Fill this in: Meta refuses an empty value.'));
                }
            }

            if ($this->input('when') === 'later' && $this->scheduledAt()?->isPast()) {
                $validator->errors()->add('scheduled_at', __('This time has already passed.'));
            }
        }];
    }

    public function launching(): bool
    {
        return $this->input('action') === 'launch';
    }

    /** The chosen time, typed on the merchant's clock, stored in UTC. */
    public function scheduledAt(): ?Carbon
    {
        if ($this->input('when') !== 'later' || blank($this->input('scheduled_at'))) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d\TH:i', (string) $this->input('scheduled_at'), (string) config('services.whatsapp.timezone'))?->utc();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Only the filters that are set, typed.
     *
     * @return array<string, mixed>
     */
    public static function filters(mixed $audience): array
    {
        $audience = is_array($audience) ? $audience : [];

        return array_filter([
            'cities' => array_values(array_map(strval(...), $audience['cities'] ?? [])),
            'store_ids' => array_values(array_map(intval(...), $audience['store_ids'] ?? [])),
            'delivered' => filter_var($audience['delivered'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'last_order' => $audience['last_order'] ?? 'any',
            'days' => (int) ($audience['days'] ?? 90),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'template_id.required' => __('Choose a template.'),
            'template_id.exists' => __('Choose an approved Marketing template of this number.'),
            'file.mimes' => __('Upload a CSV file.'),
            'file.max' => __('The file is too large. The limit is 5 MB.'),
            'scheduled_at.required' => __('Choose a date and time.'),
        ];
    }
}
