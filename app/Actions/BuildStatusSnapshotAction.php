<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Activity;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Services\GitHub\BuildStatusReadFailed;
use App\Services\GitHub\GitHubActionsClient;
use App\Services\GitHub\GitHubBuildStatusClient;
use App\Support\BuildStatus\BuildStatusParser;
use App\Support\Cast;
use App\Support\TrustedOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * What runs on the CI and agent runners now, read from GitHub for the trusted
 * organization's repositories: the self-hosted runners and the job each busy
 * one works on, the runs that have not ended, and the recent runs the board's
 * badges are worked out from. One copy serves every viewer: it is fresh for
 * FRESH_SECONDS and refreshed in the background after that, so many open
 * boards cost GitHub no more than one.
 *
 * @phpstan-import-type Runner from BuildStatusParser
 * @phpstan-import-type Run from BuildStatusParser
 * @phpstan-import-type Job from BuildStatusParser
 *
 * @phpstan-type Problem array{source: string, problem: string, status: int|null, permission: string}
 * @phpstan-type BusyJob array{id: int, name: string, url: string, runId: int, repository: string, workflow: string, ticket: string|null, startedAt: string|null}
 * @phpstan-type SnapshotRunner array{id: int, name: string, scope: string, online: bool, busy: bool, labels: list<string>, job: BusyJob|null}
 * @phpstan-type SnapshotRun array{id: int, repository: string, workflow: string, path: string, event: string, status: string, conclusion: string|null, branch: string, sha: string, pullRequests: list<int>, url: string, createdAt: string, startedAt: string|null, updatedAt: string, ticket: string|null, jobs: list<Job>}
 * @phpstan-type Snapshot array{available: bool, fetchedAt: string, repositories: list<string>, problems: list<Problem>, runners: list<SnapshotRunner>, runs: list<SnapshotRun>, recent: list<SnapshotRun>}
 */
class BuildStatusSnapshotAction
{
    public const string CACHE_KEY = 'build-status:snapshot';

    /** A copy younger than this is served as it is. */
    public const int FRESH_SECONDS = 25;

    /** An older copy is still served, while a new one is read after the response. */
    public const int STALE_SECONDS = 120;

    /** At most this many running runs have their jobs read per refresh. */
    private const int MAX_JOB_READS = 20;

    /** How many of each repository's newest runs are read. */
    private const int RECENT_RUNS = 100;

    private const string AGENT_PATH = '.github/workflows/'.GitHubActionsClient::WORKFLOW;

    public function __construct(private readonly GitHubBuildStatusClient $github) {}

    /**
     * @return Snapshot
     */
    public function handle(): array
    {
        /** @var Snapshot */
        return Cache::flexible(self::CACHE_KEY, [self::FRESH_SECONDS, self::STALE_SECONDS], fn (): array => $this->build());
    }

    /**
     * The repositories watched, as lowercase owner/name: every linked
     * repository of the trusted organization's projects, and those the
     * GITHUB_BUILD_STATUS_REPOS setting adds (a repository no project links,
     * such as the one with the runner hosts' own code).
     *
     * @return list<string>
     */
    public function repositories(): array
    {
        $trusted = TrustedOrganization::id();

        if ($trusted === null) {
            return [];
        }

        $linked = Project::query()
            ->where('organization_id', $trusted)
            ->whereNull('archived_at')
            ->get()
            ->flatMap(fn (Project $project): array => $project->githubRepoSlugs())
            ->all();
        $extra = array_map(
            fn (string $repo): string => strtolower(trim($repo)),
            explode(',', Cast::string(config('services.github.build_status_repositories'))),
        );
        $all = array_filter([...$linked, ...$extra], fn (string $repo): bool => preg_match('#\A[a-z0-9._-]+/[a-z0-9._-]+\z#', $repo) === 1);
        sort($all);

        return array_values(array_unique($all));
    }

    /**
     * @return Snapshot
     */
    public function build(): array
    {
        $repositories = $this->repositories();
        $empty = ['available' => false, 'fetchedAt' => now()->toIso8601String(), 'repositories' => $repositories, 'problems' => [], 'runners' => [], 'runs' => [], 'recent' => []];

        if ($repositories === [] || ! $this->github->configured()) {
            return $empty;
        }

        // The runs first: a repository whose runs GitHub answers 404 for is
        // one the token cannot see at all (a fine-grained token without it in
        // its list), so it is left out, its runners are not asked for, and it
        // names no problem. Its runs' problems still come after the runners'.
        $runProblems = [];
        $hidden = [];
        $runs = $this->runs($repositories, $runProblems, $hidden);
        $repositories = array_values(array_diff($repositories, $hidden));
        $problems = [];
        $runners = $this->runners($repositories, $problems);
        $problems = [...$problems, ...$runProblems];
        $tickets = $this->tickets($runs);
        $jobs = $this->jobs($runs);

        $withDetail = array_map(fn (array $run): array => [
            ...$run,
            'ticket' => $tickets[$run['id']] ?? null,
            'jobs' => $jobs[$run['id']] ?? [],
        ], $runs);

        $live = array_values(array_filter($withDetail, fn (array $run): bool => BuildStatusParser::isLive($run['status'])));
        // Running first, then the longest waiting.
        usort($live, fn (array $a, array $b): int => [$a['status'] !== 'in_progress', $a['createdAt'], $a['id']] <=> [$b['status'] !== 'in_progress', $b['createdAt'], $b['id']]);

        return [
            ...$empty,
            'available' => true,
            'repositories' => $repositories,
            'problems' => $problems,
            'runners' => $this->withBusyJobs($runners, $live),
            'runs' => $live,
            // The badges need no jobs, and the copy stays small.
            'recent' => array_map(fn (array $run): array => [...$run, 'jobs' => []], $withDetail),
        ];
    }

    /**
     * @param  list<string>  $repositories
     * @param  list<Problem>  $problems
     * @return list<Runner>
     */
    private function runners(array $repositories, array &$problems): array
    {
        $runners = [];
        $owners = array_values(array_unique(array_map(fn (string $repo): string => explode('/', $repo)[0], $repositories)));

        foreach ($owners as $owner) {
            try {
                $runners = [...$runners, ...$this->github->read('/orgs/'.rawurlencode($owner).'/actions/runners', ['per_page' => 100], fn (mixed $body): array => BuildStatusParser::runners($body, 'organization'))];
            } catch (BuildStatusReadFailed $failed) {
                $problems[] = self::problem($failed, "{$owner} (organization runners)", self::ORG_RUNNERS_PERMISSION);
            }
        }

        foreach ($repositories as $repository) {
            try {
                $runners = [...$runners, ...$this->github->read('/repos/'.self::path($repository).'/actions/runners', ['per_page' => 100], fn (mixed $body): array => BuildStatusParser::runners($body, $repository))];
            } catch (BuildStatusReadFailed $failed) {
                $problems[] = self::problem($failed, "{$repository} (repository runners)", self::REPO_RUNNERS_PERMISSION);
            }
        }

        usort($runners, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $runners;
    }

    /**
     * Each repository's newest runs: they hold the queued and running ones
     * (a run waits at most about an hour and an agent run lasts at most
     * three, far less than a hundred runs), and those waiting on a
     * concurrency group or an approval, which the status filter leaves out.
     * One list per repository keeps a refresh to a few requests. A
     * repository GitHub answers 404 for goes in $hidden, not $problems.
     *
     * @param  list<string>  $repositories
     * @param  list<Problem>  $problems
     * @param  list<string>  $hidden
     * @return list<Run>
     */
    private function runs(array $repositories, array &$problems, array &$hidden): array
    {
        $runs = [];

        foreach ($repositories as $repository) {
            try {
                $runs = [...$runs, ...$this->github->read('/repos/'.self::path($repository).'/actions/runs', ['per_page' => self::RECENT_RUNS], fn (mixed $body): array => BuildStatusParser::runs($body, $repository))];
            } catch (BuildStatusReadFailed $failed) {
                if ($failed->status === 404) {
                    $hidden[] = $repository;

                    continue;
                }

                $problems[] = self::problem($failed, "{$repository} (workflow runs)", self::RUNS_PERMISSION);
            }
        }

        return $runs;
    }

    /**
     * The jobs of the running runs, read again only once a run changed.
     *
     * @param  list<Run>  $runs
     * @return array<int, list<Job>>
     */
    private function jobs(array $runs): array
    {
        $jobs = [];
        $running = array_slice(array_values(array_filter($runs, fn (array $run): bool => $run['status'] === 'in_progress')), 0, self::MAX_JOB_READS);

        foreach ($running as $run) {
            $key = "build-status:jobs:{$run['repository']}:{$run['id']}:{$run['updatedAt']}";
            /** @var list<Job>|null $kept */
            $kept = Cache::get($key);

            if (is_array($kept)) {
                $jobs[$run['id']] = $kept;

                continue;
            }

            try {
                $jobs[$run['id']] = $this->github->read('/repos/'.self::path($run['repository'])."/actions/runs/{$run['id']}/jobs", ['per_page' => 100], BuildStatusParser::jobs(...));
                Cache::put($key, $jobs[$run['id']], self::STALE_SECONDS * 5);
            } catch (BuildStatusReadFailed) {
                // The run shows without its jobs; the next refresh tries again.
            }
        }

        return $jobs;
    }

    /**
     * The ticket each run builds or checks: an agent run by the run id the
     * tracker kept when it started it, any other run by its branch name.
     *
     * @param  list<Run>  $runs
     * @return array<int, string>
     */
    private function tickets(array $runs): array
    {
        $trusted = TrustedOrganization::id();
        $agentIds = array_values(array_map(fn (array $run): int => $run['id'], array_filter($runs, fn (array $run): bool => $run['path'] === self::AGENT_PATH)));
        $tickets = [];

        if ($agentIds !== []) {
            $started = Activity::query()
                ->where('type', 'agent_started')
                ->whereIn('data->run_id', $agentIds)
                ->whereHas('issue.project', fn (Builder $project) => $project->where('organization_id', $trusted))
                ->with('issue:id,identifier')
                ->get();

            foreach ($started as $activity) {
                if ($activity->issue !== null) {
                    $tickets[Cast::int($activity->data['run_id'] ?? 0)] = $activity->issue->identifier;
                }
            }
        }

        $candidates = [];

        foreach ($runs as $run) {
            if (! isset($tickets[$run['id']]) && $run['branch'] !== '') {
                $candidates[$run['id']] = BuildStatusParser::ticketKeys($run['branch']);
            }
        }

        $keys = array_values(array_unique(array_merge([], ...array_values($candidates))));

        if ($keys === []) {
            return $tickets;
        }

        $inTrusted = fn (Builder $query): Builder => $query->whereHas('project', fn (Builder $project) => $project->where('organization_id', $trusted));
        $known = Cast::strings(Issue::query()->tap($inTrusted)->whereIn('identifier', $keys)->pluck('identifier')->all());
        // A branch named after an Azure work item (AB41) finds the ticket synced from it.
        $workItems = array_values(array_filter(array_map(fn (string $key): ?string => str_starts_with($key, 'AB-') ? substr($key, 3) : null, $keys)));
        $azure = $workItems === [] ? [] : Issue::query()->tap($inTrusted)
            ->where('source', AzureSync::SOURCE)
            ->whereIn('external_ref', $workItems)
            ->pluck('identifier', 'external_ref')
            ->all();

        foreach ($candidates as $runId => $runKeys) {
            $match = array_values(array_intersect($runKeys, $known))[0]
                ?? array_values(array_filter(array_map(fn (string $key): ?string => str_starts_with($key, 'AB-') ? Cast::string($azure[substr($key, 3)] ?? '') : null, $runKeys)))[0]
                ?? null;

            if ($match !== null && $match !== '') {
                $tickets[$runId] = $match;
            }
        }

        return $tickets;
    }

    /**
     * Each runner with the job it runs, found by the runner name on the
     * running jobs of the running runs.
     *
     * @param  list<Runner>  $runners
     * @param  list<array{id: int, repository: string, workflow: string, ticket: string|null, jobs: list<Job>}>  $runs
     * @return list<SnapshotRunner>
     */
    private function withBusyJobs(array $runners, array $runs): array
    {
        $byRunner = [];

        foreach ($runs as $run) {
            foreach ($run['jobs'] as $job) {
                if ($job['status'] === 'in_progress' && $job['runner'] !== null) {
                    $byRunner[$job['runner']] = [
                        'id' => $job['id'],
                        'name' => $job['name'],
                        'url' => $job['url'],
                        'runId' => $run['id'],
                        'repository' => $run['repository'],
                        'workflow' => $run['workflow'],
                        'ticket' => $run['ticket'],
                        'startedAt' => $job['startedAt'],
                    ];
                }
            }
        }

        return array_map(fn (array $runner): array => [...$runner, 'job' => $byRunner[$runner['name']] ?? null], $runners);
    }

    /**
     * Why a list is missing, and the permission the token needs for it
     * (empty when GitHub failed for another reason).
     *
     * @return Problem
     */
    private static function problem(BuildStatusReadFailed $failed, string $source, string $permission): array
    {
        return [
            'source' => $source,
            'problem' => $failed->problem,
            'status' => $failed->status,
            'permission' => $failed->isPermission() ? $permission : '',
        ];
    }

    private static function path(string $repository): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $repository, 2)));
    }

    /** What the agent token needs for each list; the owner adds it on GitHub. */
    public const string ORG_RUNNERS_PERMISSION = 'Organization permission "Self-hosted runners: Read" (fine-grained token) or the admin:org scope (classic token)';

    public const string REPO_RUNNERS_PERMISSION = 'Repository permission "Administration: Read" (fine-grained token) or the repo scope (classic token)';

    public const string RUNS_PERMISSION = 'Repository permission "Actions: Read" (fine-grained token) or the repo scope (classic token)';
}
