<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Concerns\NormalizesGithubRepos;
use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRequest extends FormRequest
{
    use NormalizesGithubRepos;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The repos the project will have after this save: the submitted list, or
     * the stored one when the form leaves it out.
     *
     * @return list<string>
     */
    private function linkedRepos(Project $project): array
    {
        $submitted = $this->input('github_repos');
        $repos = is_array($submitted) ? $submitted : ($project->github_repos ?? []);

        return array_values(array_filter($repos, is_string(...)));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Project $project */
        $project = $this->route('project');

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'github_repos' => ['nullable', 'array'],
            'github_repos.*' => ['string', 'max:255'],
            'production_url' => ['nullable', 'url', 'max:255'],
            'archive_after_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'stale_after_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'agent_repo' => ['nullable', 'string', Rule::in($this->linkedRepos($project))],
            'claude_enabled' => ['sometimes', 'boolean'],
            'claude_context' => ['sometimes', 'nullable', 'string', 'max:20000'],
            // Write-only: a blank field keeps the stored token, the clear flag removes it.
            'github_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'github_token_clear' => ['sometimes', 'boolean'],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('organization_id', $project->organization_id),
            ],
            'project_type_id' => [
                'nullable',
                'integer',
                Rule::exists('project_types', 'id')->where('organization_id', $project->organization_id),
            ],
            'key' => $project->hasIssues()
                ? ['prohibited']
                : ['required', 'string', 'regex:/^[A-Z]{2,10}$/', 'unique:projects,key,'.$project->id],
        ];
    }

    /**
     * The validated project fields, without the write-only token ones.
     *
     * @return array<string, mixed>
     */
    public function projectAttributes(): array
    {
        $attributes = $this->validated();
        unset($attributes['github_token'], $attributes['github_token_clear']);

        return $attributes;
    }

    /**
     * Store a newly given GitHub token, or remove the stored one when asked.
     * A blank field leaves it as it is: the token is never sent back to fill it.
     */
    public function applyGithubToken(Project $project): void
    {
        $token = $this->validated('github_token');

        if (is_string($token) && trim($token) !== '') {
            $project->forceFill(['github_token' => trim($token)])->save();
        } elseif ($this->boolean('github_token_clear')) {
            $project->forceFill(['github_token' => null])->save();
        }
    }
}
