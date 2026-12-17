<?php

declare(strict_types=1);

namespace App\Support\BuildStatus;

use App\Support\Cast;

/**
 * GitHub's runner, workflow run and job lists folded into the few fields the
 * build status shows. Anything missing or of the wrong type reads as empty,
 * so a changed response shows less rather than failing.
 *
 * @phpstan-type Runner array{id: int, name: string, scope: string, online: bool, busy: bool, labels: list<string>}
 * @phpstan-type Run array{id: int, repository: string, workflow: string, path: string, event: string, status: string, conclusion: string|null, branch: string, sha: string, pullRequests: list<int>, url: string, createdAt: string, startedAt: string|null, updatedAt: string}
 * @phpstan-type Job array{id: int, runId: int, name: string, status: string, conclusion: string|null, runner: string|null, url: string, createdAt: string|null, startedAt: string|null}
 */
final class BuildStatusParser
{
    /** Run states that have not ended: waiting on a runner, a concurrency group or an approval, or running. */
    public const array LIVE = ['queued', 'in_progress', 'waiting', 'pending', 'requested'];

    /**
     * The runners of a `/actions/runners` answer.
     *
     * @param  string  $scope  "organization" for an org's runners, else the owner/name they belong to
     * @return list<Runner>
     */
    public static function runners(mixed $body, string $scope): array
    {
        $rows = is_array($body) && is_array($body['runners'] ?? null) ? $body['runners'] : [];

        return array_values(array_map(fn (array $row): array => [
            'id' => Cast::int($row['id'] ?? 0),
            'name' => Cast::string($row['name'] ?? ''),
            'scope' => $scope,
            'online' => ($row['status'] ?? null) === 'online',
            'busy' => ($row['busy'] ?? null) === true,
            'labels' => array_values(array_filter(array_map(
                fn (mixed $label): string => is_array($label) ? Cast::string($label['name'] ?? '') : '',
                is_array($row['labels'] ?? null) ? $row['labels'] : [],
            ), fn (string $label): bool => $label !== '')),
        ], array_filter($rows, is_array(...))));
    }

    /**
     * The runs of a `/actions/runs` answer.
     *
     * @return list<Run>
     */
    public static function runs(mixed $body, string $repository): array
    {
        $rows = is_array($body) && is_array($body['workflow_runs'] ?? null) ? $body['workflow_runs'] : [];

        return array_values(array_map(fn (array $row): array => [
            'id' => $row['id'],
            'repository' => strtolower($repository),
            'workflow' => Cast::string($row['name'] ?? ''),
            'path' => Cast::string($row['path'] ?? ''),
            'event' => Cast::string($row['event'] ?? ''),
            'status' => Cast::string($row['status'] ?? ''),
            'conclusion' => is_string($row['conclusion'] ?? null) ? $row['conclusion'] : null,
            'branch' => Cast::string($row['head_branch'] ?? ''),
            'sha' => Cast::string($row['head_sha'] ?? ''),
            'pullRequests' => array_values(array_filter(array_map(
                fn (mixed $pr): int => is_array($pr) ? Cast::int($pr['number'] ?? 0) : 0,
                is_array($row['pull_requests'] ?? null) ? $row['pull_requests'] : [],
            ))),
            'url' => Cast::string($row['html_url'] ?? ''),
            'createdAt' => Cast::string($row['created_at'] ?? ''),
            'startedAt' => is_string($row['run_started_at'] ?? null) ? $row['run_started_at'] : null,
            'updatedAt' => Cast::string($row['updated_at'] ?? ''),
        ], array_filter($rows, fn (mixed $row): bool => is_array($row) && is_int($row['id'] ?? null))));
    }

    /**
     * The jobs of a `/actions/runs/{id}/jobs` answer.
     *
     * @return list<Job>
     */
    public static function jobs(mixed $body): array
    {
        $rows = is_array($body) && is_array($body['jobs'] ?? null) ? $body['jobs'] : [];

        return array_values(array_map(fn (array $row): array => [
            'id' => Cast::int($row['id'] ?? 0),
            'runId' => Cast::int($row['run_id'] ?? 0),
            'name' => Cast::string($row['name'] ?? ''),
            'status' => Cast::string($row['status'] ?? ''),
            'conclusion' => is_string($row['conclusion'] ?? null) ? $row['conclusion'] : null,
            'runner' => is_string($row['runner_name'] ?? null) && $row['runner_name'] !== '' ? $row['runner_name'] : null,
            'url' => Cast::string($row['html_url'] ?? ''),
            'createdAt' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'startedAt' => is_string($row['started_at'] ?? null) ? $row['started_at'] : null,
        ], array_filter($rows, is_array(...))));
    }

    /**
     * The ticket keys a branch name may carry, in the order they appear:
     * `feature/AB41-PB38-slug` gives AB-41 and PB-38, `fix/PB-12-slug` gives
     * PB-12. The caller keeps the ones that name a ticket it knows.
     *
     * @return list<string>
     */
    public static function ticketKeys(string $branch): array
    {
        $slash = strpos($branch, '/');
        $name = $slash === false ? $branch : substr($branch, $slash + 1);

        // Only the leading upper case keys: the slug after them is lower case, so
        // a word like "step2" in it is not a ticket.
        if (preg_match('/\A((?:[A-Z][A-Z0-9]*?-?\d+(?:-|\z))+)/', $name, $lead) !== 1) {
            return [];
        }

        preg_match_all('/([A-Z][A-Z0-9]*?)-?(\d+)(?:-|\z)/', $lead[1], $matches, PREG_SET_ORDER);

        return array_values(array_unique(array_map(
            fn (array $match): string => $match[1].'-'.$match[2],
            $matches,
        )));
    }

    /** Whether a run has not ended yet. */
    public static function isLive(string $status): bool
    {
        return in_array($status, self::LIVE, true);
    }
}
