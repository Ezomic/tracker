<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOrganizationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Each part of the page saves on its own: the switch sends only the
     * switch, the key form only the key (null removes it).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ai_drafting_enabled' => ['sometimes', 'boolean'],
            'anthropic_api_key' => ['sometimes', 'nullable', 'string', 'starts_with:sk-ant-', 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'anthropic_api_key.starts_with' => __('An Anthropic API key starts with sk-ant-.'),
        ];
    }
}
