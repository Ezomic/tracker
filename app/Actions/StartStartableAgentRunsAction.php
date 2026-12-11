<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\GitHub\AgentRunFailed;
use App\Support\AgentPlan;
use Illuminate\Database\Eloquent\Collection;

class StartStartableAgentRunsAction
{
    public function __construct(private readonly StartAgentRunAction $start) {}

    /**
     * Start Claude on every backlog ticket of the project whose last readiness
     * check says it can start, in board order. Each starts in the repositories
     * of its plan that can start now, else in the given one. One failing
     * ticket does not stop the rest.
     *
     * Started by itself (auto), it takes the most urgent first, skips tickets
     * whose check is out of date, and stops after the given number.
     *
     * @return array{started: list<string>, failed: list<string>}
     */
    public function handle(Project $project, User $user, string $repository, ?int $limit = null, bool $auto = false): array
    {
        $started = [];
        $failed = [];

        // One at a time, as the single-ticket button loads it: starting a run
        // reaches relations (watchers, epic, comments) a batch load would miss.
        foreach ($this->startable($project, $auto)->modelKeys() as $id) {
            if ($limit !== null && count($started) >= $limit) {
                break;
            }

            $issue = Issue::query()->findOrFail($id);

            try {
                $plan = AgentPlan::startable($issue, again: true);
                $plan === []
                    ? $this->start->handle($issue, $user, $issue->nextAgentRepository() ?? $repository)
                    : $this->start->startPlan($issue, $user, $plan);
                $started[] = $issue->identifier;
            } catch (AgentRunFailed) {
                $failed[] = $issue->identifier;
            }
        }

        return ['started' => $started, 'failed' => $failed];
    }

    /**
     * Epics are left out: they are split into sub-issues, which are built one by one.
     * So are tickets that wait on another one that is not done.
     *
     * @return Collection<int, Issue>
     */
    public function startable(Project $project, bool $auto = false): Collection
    {
        $issues = $project->issues()
            ->where('status', IssueStatus::Backlog)
            ->notArchived()
            ->whereDoesntHave('children')
            ->orderBy('board_position')
            ->oldest()
            ->with('openBlockers')
            ->get()
            ->filter(fn (Issue $issue): bool => $issue->openBlockers->isEmpty()
                && ($issue->readiness['can_start'] ?? $issue->readiness['ready'] ?? false)
                // Started by itself, a ticket must be checked as it reads now.
                && (! $auto || ! $issue->readinessOutdated()));

        return $auto
            ? $issues->sortBy(fn (Issue $issue): int => self::URGENCY[$issue->priority->value], SORT_NUMERIC)->values()
            : $issues->values();
    }

    /** Most urgent first; within one priority the board order stays. */
    private const array URGENCY = ['urgent' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'none' => 4];
}
