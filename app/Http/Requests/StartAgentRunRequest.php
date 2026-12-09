<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Issue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StartAgentRunRequest extends FormRequest
{
    public const int CONTEXT_MAX = 5000;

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
        return [
            'repository' => ['nullable', 'string'],
            'context' => ['nullable', 'string', 'max:'.self::CONTEXT_MAX],
            'clean' => ['sometimes', 'boolean'],
        ];
    }

    /** What the person starting the run wants Claude to know, or null for nothing. */
    public function context(): ?string
    {
        $context = trim($this->string('context')->toString());

        return $context === '' ? null : $context;
    }
}
