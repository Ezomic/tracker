<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAgentAutoStartRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'max_running' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'auto_merge' => ['sometimes', 'boolean'],
        ];
    }
}
