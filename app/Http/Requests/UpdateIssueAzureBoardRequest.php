<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AzureSync;
use App\Models\Issue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateIssueAzureBoardRequest extends FormRequest
{
    public function authorize(): bool
    {
        $issue = $this->route('issue');

        return $issue instanceof Issue && ($this->user()?->can('update', $issue) ?? false);
    }

    /**
     * Only an issue already on a board moves, and only to a ticked one.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $issue = $this->route('issue');
        $sync = $issue instanceof Issue && $issue->azure_board !== null ? AzureSync::pushingFor($issue->project_id) : null;

        return [
            'board' => ['required', 'string', Rule::in(array_values($sync?->teamsByArea() ?? []))],
        ];
    }
}
