<?php

namespace App\Http\Requests\WhatsApp;

use App\Enums\WhatsAppTemplateCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTemplateRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9 _-]+$/'],
            'language' => ['required', Rule::in(['fr', 'ar', 'en'])],
            'category' => ['required', Rule::enum(WhatsAppTemplateCategory::class)],
            'header_type' => ['nullable', Rule::in(['text'])],
            'header_text' => ['nullable', 'string', 'max:60', 'required_if:header_type,text'],
            'body' => ['required', 'string', 'max:1024'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:3'],
            'buttons.*.text' => ['required', 'string', 'max:25'],
            'buttons.*.payload' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_:-]+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => __('Only letters, numbers, spaces, dashes and underscores.'),
            'buttons.*.payload.regex' => __('Payloads use lowercase letters, numbers, dashes and underscores.'),
        ];
    }
}
