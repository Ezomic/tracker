<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use App\Support\Cast;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreIssueRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('parent') === '') {
            $this->merge(['parent' => null]);
        }

        if ($this->input('assignee') === '') {
            $this->merge(['assignee' => null]);
        }

        if ($this->input('template') === '') {
            $this->merge(['template' => null]);
        }

        // Accept labels as a comma-separated string as well as an array, so
        // curl callers don't have to build a JSON array.
        if (is_string($this->input('labels'))) {
            $names = array_values(array_filter(array_map('trim', explode(',', $this->input('labels')))));
            $this->merge(['labels' => $names]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'project' => ['required', 'string', 'exists:projects,key'],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(IssueType::class)],
            'description' => ['nullable', 'string'],
            // An external reference is only meaningful as a pair: a source with
            // no ref cannot be deduplicated, a ref with no source is ambiguous.
            'source' => ['nullable', 'string', 'max:64', 'required_with:external_ref'],
            'external_ref' => ['nullable', 'string', 'max:255', 'required_with:source'],
            // Whoever reported it, when they have no account here. For arbo this
            // is an HMAC pseudonym, so it is never resolved against users.
            'external_reporter' => ['nullable', 'string', 'max:255'],
            // Display names for people with no account here, unlike
            // external_reporter which is an opaque id for the filing app.
            // A member or a name is the assignee, never both.
            'assignee_name' => ['nullable', 'string', 'max:255', 'prohibits:assignee'],
            'reporter_name' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', Rule::enum(IssuePriority::class)],
            'labels' => ['nullable', 'array'],
            'labels.*' => [
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $project = Project::query()->where('key', $this->input('project'))->first();

                    if ($project === null) {
                        return;
                    }

                    $exists = Label::query()
                        ->forProject($project)
                        ->whereRaw('lower(name) = ?', [Str::lower(Cast::string($value))])
                        ->exists();

                    if (! $exists) {
                        $fail('The label "'.Cast::string($value).'" does not exist for this project.');
                    }
                },
            ],
            'template' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $project = Project::query()->where('key', $this->input('project'))->first();

                    if ($project === null) {
                        return;
                    }

                    $exists = $project->organization
                        ?->issueTemplates()
                        ->whereRaw('lower(name) = ?', [Str::lower(Cast::string($value))])
                        ->exists() ?? false;

                    if (! $exists) {
                        $fail('The selected template does not exist for this project.');
                    }
                },
            ],
            'assignee' => [
                'nullable',
                'email',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $project = Project::query()->where('key', $this->input('project'))->first();
                    $user = User::query()->where('email', Str::lower(Cast::string($value)))->first();

                    if ($project === null) {
                        return;
                    }

                    if ($user === null || ! $project->hasMember($user)) {
                        $fail('The assignee must be a member of this project.');
                    }
                },
            ],
            'parent' => [
                'nullable',
                'string',
                Rule::exists('issues', 'identifier')->where('parent_id', null),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $parent = Issue::query()->where('identifier', $value)->first();

                    if ($parent !== null && strcasecmp($parent->project->key, $this->string('project')->toString()) !== 0) {
                        $fail('The parent issue must belong to the same project.');
                    }
                },
            ],
        ];
    }
}
