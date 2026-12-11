<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * @phpstan-type Overview array{project: string, key: string, questions: list<array{identifier: string, title: string, count: int}>, review: list<array{identifier: string, title: string}>, started: list<string>, failed: list<string>, blocked: int}
 */
class BuildDailyOverviewAction
{
    /** How many tickets a list in the mail names before it says how many more. */
    public const int LISTED = 10;

    /**
     * What happened in a project since yesterday and what waits on its
     * product owner: questions from the checks, tickets to review, what
     * Claude started, what failed, and how many tickets are blocked. Null
     * when there is nothing to tell.
     *
     * @return Overview|null
     */
    public function handle(Project $project): ?array
    {
        $open = $project->issues()->notArchived()->where('status', '!=', IssueStatus::Done)->whereDoesntHave('children')->with('openBlockers')->orderBy('number')->get();

        $questions = $open
            ->map(fn (Issue $issue): array => [
                'identifier' => $issue->identifier,
                'title' => $issue->title,
                'count' => count(array_filter($issue->readiness['gaps'] ?? [], fn (array $gap): bool => $gap['question'] !== '')),
            ])
            ->filter(fn (array $item): bool => $item['count'] > 0)
            ->all();

        $review = $open->filter(fn (Issue $issue): bool => $issue->status === IssueStatus::InReview)
            ->map(fn (Issue $issue): array => ['identifier' => $issue->identifier, 'title' => $issue->title])
            ->all();

        $overview = [
            'project' => $project->name,
            'key' => $project->key,
            'questions' => array_values($questions),
            'review' => array_values($review),
            'started' => $this->since($project, 'agent_started', fn (Activity $activity): bool => true),
            'failed' => $this->since($project, 'agent_finished', fn (Activity $activity): bool => ($activity->data['conclusion'] ?? null) !== 'success'),
            'blocked' => $open->filter(fn (Issue $issue): bool => $issue->openBlockers->isNotEmpty())->count(),
        ];

        return $overview['questions'] === [] && $overview['review'] === [] && $overview['started'] === [] && $overview['failed'] === [] ? null : $overview;
    }

    /**
     * The tickets with an activity of this type in the last day.
     *
     * @param  callable(Activity): bool  $keep
     * @return list<string>
     */
    private function since(Project $project, string $type, callable $keep): array
    {
        /** @var Collection<int, Activity> $activities */
        $activities = Activity::query()
            ->where('type', $type)
            ->where('created_at', '>=', now()->subDay())
            ->whereHas('issue', fn ($query) => $query->where('project_id', $project->id))
            ->with('issue:id,identifier')
            ->orderBy('id')
            ->get();

        return array_values(array_unique($activities->filter($keep)->map(fn (Activity $activity): string => $activity->issue->identifier ?? '')->filter()->all()));
    }
}
