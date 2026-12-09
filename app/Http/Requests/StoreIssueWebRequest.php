<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Http\Requests\Concerns\ResolvesCurrentUser;
use App\Models\Project;
use App\Models\User;
use App\Rules\AssignableEpic;
use App\Support\Cast;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIssueWebRequest extends FormRequest
{
    use ResolvesCurrentUser;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('parent_id') === '') {
            $this->merge(['parent_id' => null]);
        }

        if ($this->input('template_id') === '') {
            $this->merge(['template_id' => null]);
        }

        if ($this->input('priority') === '') {
            $this->merge(['priority' => null]);
        }

        if ($this->input('assignee_id') === '') {
            $this->merge(['assignee_id' => null]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $organizationId = Project::query()->whereKey($this->input('project_id'))->value('organization_id');
        $organizationId = is_int($organizationId) ? $organizationId : null;
        $project = Project::query()->find($this->input('project_id'));

        return [
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(IssueType::class)],
            'priority' => ['nullable', Rule::enum(IssuePriority::class)],
            'description' => ['nullable', 'string'],
            'parent_id' => [
                'nullable',
                'integer',
                AssignableEpic::in($organizationId, $this->currentUser()),
            ],
            'assignee_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($project): void {
                    $user = User::query()->whereKey(Cast::int($value))->first();

                    if ($project instanceof Project && ($user === null || ! $project->hasMember($user))) {
                        $fail('The assignee must be a member of this project.');
                    }
                },
            ],
            // Someone with no account here. A member or a name, never both.
            'assignee_name' => ['nullable', 'string', 'max:255', 'prohibits:assignee_id'],
            'reporter_name' => ['nullable', 'string', 'max:255'],
            'template_id' => [
                'nullable',
                'integer',
                Rule::exists('issue_templates', 'id')->where('organization_id', $organizationId),
            ],
        ];
    }
}
