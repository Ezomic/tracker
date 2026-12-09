<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Issue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DraftAgentContextRequest extends FormRequest
{
    public function authorize(): bool
    {
        $issue = $this->route('issue');

        return $issue instanceof Issue && ($this->user()?->can('update', $issue->project) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $issue = $this->route('issue');

        return [
            'repository' => ['nullable', 'string', Rule::in($issue instanceof Issue ? $issue->project->agentRepositories() : [])],
            'clean' => ['sometimes', 'boolean'],
        ];
    }

    /** The repository the run would start in: the picked one, else the ticket's next or the project's. */
    public function repository(Issue $issue): string
    {
        $picked = $this->string('repository')->toString();

        return $picked !== '' ? $picked : (string) ($issue->nextAgentRepository() ?? $issue->project->agentRepository());
    }
}
