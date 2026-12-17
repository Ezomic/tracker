<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\GitHub\GitHubActionsClient;
use App\Support\TrustedOrganization;
use Illuminate\Database\Eloquent\Builder;

/**
 * The build badge of each ticket the person sees on the board: its agent run
 * while one runs, else the state of ci on its pull request's last commit.
 *
 * ci on an agent's pull request is started by hand (workflow_dispatch); the
 * runs GitHub starts by itself on the pull request end skipped or cancelled.
 * So the newest dispatched ci run counts, and only without one the newest
 * other run that did not end skipped or cancelled.
 *
 * @phpstan-import-type Snapshot from BuildStatusSnapshotAction
 * @phpstan-import-type SnapshotRun from BuildStatusSnapshotAction
 *
 * @phpstan-type Badge array{state: string, url: string, repository: string}
 */
class BuildBadgesAction
{
    /** The workflow file that checks a change. */
    public const string CI_WORKFLOW = 'ci.yml';

    private const string AGENT_PATH = '.github/workflows/'.GitHubActionsClient::WORKFLOW;

    /**
     * @param  Snapshot  $snapshot
     * @return array<string, Badge> by ticket identifier
     */
    public function handle(User $user, array $snapshot): array
    {
        $trusted = TrustedOrganization::id();

        if ($trusted === null || ! $snapshot['available']) {
            return [];
        }

        $agentTickets = array_values(array_filter(array_map(
            fn (array $run): ?string => $run['path'] === self::AGENT_PATH ? $run['ticket'] : null,
            $snapshot['runs'],
        )));

        $issues = Issue::query()
            ->visibleTo($user)
            ->notArchived()
            ->whereHas('project', fn (Builder $project) => $project->where('organization_id', $trusted))
            ->where(fn (Builder $query) => $query
                ->whereHas('pullRequests', fn (Builder $pr) => $pr->whereIn('state', [PullRequestState::Open->value, PullRequestState::Draft->value]))
                ->orWhereIn('identifier', $agentTickets))
            ->with(['pullRequests' => fn ($pr) => $pr->whereIn('state', [PullRequestState::Open->value, PullRequestState::Draft->value])])
            ->get();

        $badges = [];

        foreach ($issues as $issue) {
            $badge = $this->badge($issue, $snapshot);

            if ($badge !== null) {
                $badges[$issue->identifier] = $badge;
            }
        }

        return $badges;
    }

    /**
     * @param  Snapshot  $snapshot
     * @return Badge|null
     */
    public function badge(Issue $issue, array $snapshot): ?array
    {
        $agent = $this->newest(array_filter($snapshot['runs'], fn (array $run): bool => $run['path'] === self::AGENT_PATH && $run['ticket'] === $issue->identifier));

        if ($agent !== null) {
            return ['state' => $agent['status'] === 'in_progress' ? 'agent_running' : 'agent_queued', 'url' => $agent['url'], 'repository' => $agent['repository']];
        }

        /** @var array<string, string> $heads repository => head commit */
        $heads = [];

        foreach ($issue->pullRequests as $pullRequest) {
            /** @var PullRequest $pullRequest */
            if ($pullRequest->head_sha !== null && $pullRequest->head_sha !== '') {
                $heads[strtolower($pullRequest->repository)] = $pullRequest->head_sha;
            }
        }

        if ($heads === []) {
            return null;
        }

        // The live list is the newer word on a run the recent list also holds.
        $byId = [];

        foreach ([...$snapshot['recent'], ...$snapshot['runs']] as $run) {
            $byId[$run['id']] = $run;
        }

        $ci = array_filter($byId, fn (array $run): bool => str_ends_with($run['path'], '/'.self::CI_WORKFLOW)
            && ($heads[$run['repository']] ?? null) === $run['sha']
            && ! in_array($run['conclusion'], ['skipped', 'cancelled'], true));
        $run = $this->newest(array_filter($ci, fn (array $run): bool => $run['event'] === 'workflow_dispatch')) ?? $this->newest($ci);

        return $run === null ? null : ['state' => self::ciState($run), 'url' => $run['url'], 'repository' => $run['repository']];
    }

    /**
     * @param  SnapshotRun  $run
     */
    public static function ciState(array $run): string
    {
        return match (true) {
            $run['status'] === 'in_progress' => 'ci_running',
            $run['status'] !== 'completed' => 'ci_queued',
            in_array($run['conclusion'], ['success', 'neutral'], true) => 'ci_green',
            default => 'ci_failed',
        };
    }

    /**
     * @param  array<array-key, SnapshotRun>  $runs
     * @return SnapshotRun|null
     */
    private function newest(array $runs): ?array
    {
        usort($runs, fn (array $a, array $b): int => [$b['createdAt'], $b['id']] <=> [$a['createdAt'], $a['id']]);

        return $runs[0] ?? null;
    }
}
