<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Models\Issue;
use App\Models\Note;
use App\Models\Project;
use App\Services\Planning\TicketPlanFailed;
use App\Services\Planning\TicketPlanner;
use App\Support\ClaudeUsageTag;
use App\Support\TicketText;
use Illuminate\Support\Collection;

class DraftTicketsFromNoteAction
{
    public const int MAX_TICKETS = 20;

    /** Enough of the open tickets for a duplicate check without a huge prompt. */
    private const int MAX_OPEN = 300;

    private const int TITLE_MAX = 255;

    public function __construct(private readonly TicketPlanner $planner) {}

    /**
     * Proposed tickets for the note, kept only to what the create step would
     * accept: an epic or duplicate that does not exist is dropped.
     *
     * @return list<array{title: string, description: string, type: string, priority: string, parent_id: int|null, epic: string|null, duplicate_of: string|null}>
     *
     * @throws TicketPlanFailed
     */
    public function handle(Note $note): array
    {
        $epics = $this->epics($note);
        $open = $this->openTickets($note);
        $proposals = $this->planner->plan("# {$note->title}\n\n{$note->body}", $this->context($epics, $open, $note->project), ClaudeUsageTag::for(ClaudeUsageTag::NOTES, $note->project));

        $drafts = [];

        foreach (array_slice($proposals, 0, self::MAX_TICKETS) as $proposal) {
            $draft = is_array($proposal) ? $this->draft($proposal, $epics, $open) : null;

            if ($draft !== null) {
                $drafts[] = $draft;
            }
        }

        return $drafts;
    }

    /**
     * @param  array<mixed>  $proposal
     * @param  Collection<string, Issue>  $epics
     * @param  Collection<string, Issue>  $open
     * @return array{title: string, description: string, type: string, priority: string, parent_id: int|null, epic: string|null, duplicate_of: string|null}|null
     */
    private function draft(array $proposal, Collection $epics, Collection $open): ?array
    {
        $title = mb_substr(trim($this->string($proposal['title'] ?? null)), 0, self::TITLE_MAX);

        if ($title === '') {
            return null;
        }

        $epic = $epics->get($this->string($proposal['epic'] ?? null));
        $duplicate = $open->get($this->string($proposal['duplicate_of'] ?? null));

        return [
            'title' => $title,
            'description' => trim($this->string($proposal['description'] ?? null)),
            'type' => (IssueType::tryFrom($this->string($proposal['type'] ?? null)) ?? IssueType::Feature)->value,
            'priority' => (IssuePriority::tryFrom($this->string($proposal['priority'] ?? null)) ?? IssuePriority::None)->value,
            'parent_id' => $epic?->id,
            'epic' => $epic?->identifier,
            'duplicate_of' => $duplicate?->identifier,
        ];
    }

    /**
     * Open top-level tickets that already have children, by identifier.
     *
     * @return Collection<string, Issue>
     */
    private function epics(Note $note): Collection
    {
        return Issue::query()
            ->where('project_id', $note->project_id)
            ->whereNull('parent_id')
            ->whereHas('children')
            ->notArchived()
            ->where('status', '!=', IssueStatus::Done)
            ->get(['id', 'identifier', 'title'])
            ->keyBy('identifier');
    }

    /**
     * @return Collection<string, Issue>
     */
    private function openTickets(Note $note): Collection
    {
        return Issue::query()
            ->where('project_id', $note->project_id)
            ->notArchived()
            ->where('status', '!=', IssueStatus::Done)
            ->orderByDesc('number')
            ->limit(self::MAX_OPEN)
            ->get(['id', 'identifier', 'title'])
            ->keyBy('identifier');
    }

    /**
     * @param  Collection<string, Issue>  $epics
     * @param  Collection<string, Issue>  $open
     */
    private function context(Collection $epics, Collection $open, Project $project): string
    {
        $text = "Epics:\n".$this->lines($epics)."\n\nOpen tickets:\n".$this->lines($open);
        $shared = TicketText::projectContext($project);

        return $shared === null ? $text : "{$text}\n\n{$shared}";
    }

    /**
     * @param  Collection<string, Issue>  $issues
     */
    private function lines(Collection $issues): string
    {
        return $issues->isEmpty()
            ? '(none)'
            : $issues->map(fn (Issue $issue): string => "- {$issue->identifier}: {$issue->title}")->implode("\n");
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
