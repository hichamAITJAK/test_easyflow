<?php

namespace App\Http\Requests\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAutomationRequest extends FormRequest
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
        $businessId = $this->user()->business_id;

        return [
            'name' => ['required', 'string', 'max:120'],
            'trigger' => ['required', Rule::enum(WhatsAppAutomationTrigger::class)->except(WhatsAppAutomationTrigger::MESSAGE_RECEIVED)],
            'template_id' => ['required', 'integer', Rule::exists('whatsapp_templates', 'id')->where('business_id', $businessId)],
            'store_ids' => ['nullable', 'array'],
            'store_ids.*' => ['integer', Rule::exists('stores', 'id')->where('business_id', $businessId)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
