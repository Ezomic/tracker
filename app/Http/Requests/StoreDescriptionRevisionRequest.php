<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\IssueDescriptionRevision;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDescriptionRevisionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', Rule::in([IssueDescriptionRevision::BEFORE_IMPROVE, IssueDescriptionRevision::BEFORE_RESTORE, IssueDescriptionRevision::BEFORE_ANSWERS])],
        ];
    }
}
