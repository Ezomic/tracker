<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Actions\DraftTicketsFromNoteAction;
use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Models\Project;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTicketsFromNoteRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Project $project */
        $project = $this->route('project');

        return [
            'tickets' => ['required', 'array', 'min:1', 'max:'.DraftTicketsFromNoteAction::MAX_TICKETS],
            'tickets.*.title' => ['required', 'string', 'max:255'],
            'tickets.*.description' => ['nullable', 'string', 'max:50000'],
            'tickets.*.type' => ['required', Rule::enum(IssueType::class)],
            'tickets.*.priority' => ['required', Rule::enum(IssuePriority::class)],
            'tickets.*.parent_id' => [
                'nullable',
                'integer',
                Rule::exists('issues', 'id')->where('project_id', $project->id)->whereNull('parent_id')->whereNull('archived_at'),
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string|null, type: string, priority: string, parent_id: int|null}>
     */
    public function tickets(): array
    {
        /** @var list<array<string, mixed>> $tickets */
        $tickets = $this->validated('tickets');

        return array_map(fn (array $ticket): array => [
            'title' => Cast::string($ticket['title']),
            'description' => isset($ticket['description']) ? Cast::string($ticket['description']) : null,
            'type' => Cast::string($ticket['type']),
            'priority' => Cast::string($ticket['priority']),
            'parent_id' => isset($ticket['parent_id']) ? Cast::int($ticket['parent_id']) : null,
        ], $tickets);
    }
}
