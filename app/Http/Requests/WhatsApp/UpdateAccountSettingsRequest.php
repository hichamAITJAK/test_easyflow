<?php

namespace App\Http\Requests\WhatsApp;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountSettingsRequest extends FormRequest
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
        $exists = Rule::exists('whatsapp_templates', 'id')->where('business_id', $this->user()->business_id);

        return [
            'auto_confirmation_enabled' => ['required', 'boolean'],
            'confirmation_template_id' => ['nullable', 'integer', $exists],
            'thank_you_template_id' => ['nullable', 'integer', $exists],
        ];
    }
}
