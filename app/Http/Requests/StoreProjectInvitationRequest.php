<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ProjectLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectInvitationRequest extends FormRequest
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
            'email' => ['required', 'email', 'max:255'],
            'level' => ['required', Rule::in([
                ProjectLevel::Admin->value,
                ProjectLevel::Write->value,
                ProjectLevel::Read->value,
            ])],
        ];
    }
}
