<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Models\Issue;
use App\Models\Note;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateTicketsFromNoteAction
{
    public function __construct(private readonly CreateIssueAction $create = new CreateIssueAction) {}

    /**
     * Create the tickets the person kept, each ending with a link back to
     * the note. All or none: a failure part way leaves no half batch.
     *
     * @param  list<array{title: string, description: string|null, type: string, priority: string, parent_id: int|null}>  $tickets
     * @return list<Issue>
     */
    public function handle(Note $note, User $owner, array $tickets): array
    {
        $link = '['.$note->title.']('.route('projects.notes.show', ['project' => $note->project->key, 'note' => $note->id]).')';

        return DB::transaction(fn (): array => array_map(
            fn (array $ticket): Issue => $this->create->handle(
                project: $note->project,
                title: $ticket['title'],
                type: IssueType::from($ticket['type']),
                description: trim(($ticket['description'] ?? '')."\n\n---\n".__('From note: :link', ['link' => $link])),
                parent: $ticket['parent_id'] === null ? null : Issue::query()->find($ticket['parent_id']),
                owner: $owner,
                priority: IssuePriority::from($ticket['priority']),
            ),
            $tickets,
        ));
    }
}
