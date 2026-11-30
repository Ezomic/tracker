<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Project;
use App\Rules\RepositoryFolder;
use App\Support\GitHubRepository;
use App\Support\TrustedOrganization;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDocsSyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageDocsSync', $this->route('project')) ?? false;
    }

    /**
     * Switching sync off asks for nothing else, so it works even after the
     * repository was unlinked.
     *
     * @return array<string, array<mixed>|ValidationRule|string>
     */
    public function rules(): array
    {
        $rules = ['enabled' => ['required', 'boolean']];

        if (! $this->boolean('enabled')) {
            return $rules;
        }

        /** @var Project $project */
        $project = $this->route('project');

        $rules['enabled'][] = function (string $attribute, mixed $value, Closure $fail) use ($project): void {
            if (! TrustedOrganization::owns($project)) {
                $fail(__('Docs sync is not available to the organization of this project.'));
            }
        };

        return $rules + [
            'repository' => ['bail', 'required', 'string', Rule::in(GitHubRepository::linkedTo($project))],
            'folder' => ['bail', 'required', new RepositoryFolder],
        ];
    }

    public function repository(): string
    {
        return $this->string('repository')->toString();
    }

    /** With exactly one trailing slash. */
    public function folder(): string
    {
        return rtrim($this->string('folder')->toString(), '/').'/';
    }
}
