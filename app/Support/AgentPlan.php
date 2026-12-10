<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PullRequestState;
use App\Models\Issue;

/**
 * How Claude builds a ticket across the repositories its readiness check
 * named: which may start now, which wait on another, and when all of them
 * are built. A repository that needs no other starts at once, next to the
 * rest; one that needs another starts as soon as that one is built (its pull
 * request is open and no run builds it any more), not once it is merged.
 */
final class AgentPlan
{
    /**
     * For each repository of the plan, the ones before it in the plan it
     * needs built first. A check from before it named these (or a repository
     * it did not answer for) has each wait on the one before it, so those are
     * built one after the other, as they always were. Only earlier ones count,
     * so two repositories can never wait on each other.
     *
     * @return array<string, list<string>>
     */
    public static function needs(Issue $issue): array
    {
        $plan = $issue->agentRepositoryPlan();
        $stored = $issue->readiness['repository_needs'] ?? null;
        $needs = [];

        foreach ($plan as $index => $repository) {
            $before = array_slice($plan, 0, $index);

            $needs[$repository] = is_array($stored) && is_array($stored[$repository] ?? null)
                ? array_values(array_filter($stored[$repository], fn (mixed $need): bool => in_array($need, $before, true)))
                : ($index === 0 ? [] : [$plan[$index - 1]]);
        }

        return $needs;
    }

    /**
     * The repositories of the plan Claude can start in now, in plan order:
     * not being built, no pull request open or merged there yet, and every
     * one they need is built. On its own the flow starts each repository
     * once; a person starting Claude ($again) also starts again where an
     * earlier run ended without a pull request.
     *
     * @return list<string>
     */
    public static function startable(Issue $issue, bool $again = false): array
    {
        $started = $again ? [] : self::started($issue);
        $taken = [...self::building($issue), ...self::withPullRequest($issue)];
        $built = self::built($issue);
        $startable = [];

        foreach (self::needs($issue) as $repository => $needs) {
            $key = strtolower($repository);

            if (in_array($key, $started, true) || in_array($key, $taken, true)) {
                continue;
            }

            if (array_diff(array_map(strtolower(...), $needs), $built) === []) {
                $startable[] = $repository;
            }
        }

        return $startable;
    }

    /**
     * Each repository of the plan with where it is: merged, built (its pull
     * request waits for review), building, starting now, or waiting on the
     * ones it needs. Empty when there is no plan of two or more.
     *
     * @return list<array{repository: string, state: 'merged'|'built'|'building'|'now'|'waiting', needs: list<string>}>
     */
    public static function steps(Issue $issue): array
    {
        $needs = self::needs($issue);

        if (count($needs) < 2) {
            return [];
        }

        $merged = array_map(strtolower(...), [
            ...$issue->mergedRepositories(),
            ...$issue->pullRequests()->where('state', PullRequestState::Merged)->pluck('repository')->map(fn (mixed $repository): string => Cast::string($repository))->all(),
        ]);
        $open = $issue->pullRequests()->whereIn('state', [PullRequestState::Open, PullRequestState::Draft])->pluck('repository')
            ->map(fn (mixed $repository): string => strtolower(Cast::string($repository)))->all();
        $building = self::building($issue);
        $startable = self::startable($issue, again: true);
        $steps = [];

        foreach ($needs as $repository => $before) {
            $key = strtolower($repository);
            $state = match (true) {
                in_array($key, $building, true) => 'building',
                in_array($key, $open, true) => 'built',
                in_array($key, $merged, true) => 'merged',
                in_array($repository, $startable, true) => 'now',
                default => 'waiting',
            };

            $steps[] = ['repository' => $repository, 'state' => $state, 'needs' => $before];
        }

        return $steps;
    }

    /**
     * Whether every repository of the plan has a pull request for the ticket
     * and no run builds any of them, so a person can review all of it. A
     * ticket Claude never started is ready as soon as it has a pull request,
     * as it always was. $opening is the repository whose pull request opens
     * now: its own run is still ending, so only the others' runs count.
     */
    public static function readyForReview(Issue $issue, ?string $opening = null): bool
    {
        if (! $issue->activities()->where('type', 'agent_started')->exists()) {
            return true;
        }

        $opening = $opening === null ? null : strtolower($opening);
        $building = array_filter(self::building($issue), fn (string $repository): bool => $repository !== $opening);

        $plan = array_map(strtolower(...), $issue->agentRepositoryPlan());

        // A pull request outside the plan (Claude started in another repository
        // by hand) is reviewed on its own, as it always was.
        if ($building !== [] || ($opening !== null && ! in_array($opening, $plan, true))) {
            return $building === [];
        }

        $withPullRequest = self::withPullRequest($issue);

        foreach ($plan as $repository) {
            if (! in_array($repository, $withPullRequest, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Nothing of the ticket waits for review or is being built: no open pull
     * request and no run. Merged work is done and does not count.
     */
    public static function idle(Issue $issue): bool
    {
        return self::building($issue) === []
            && ! $issue->pullRequests()->whereIn('state', [PullRequestState::Open, PullRequestState::Draft])->exists();
    }

    /**
     * The repositories (lower case) whose work for the ticket is built: a pull
     * request is open or merged there and no run builds there now.
     *
     * @return list<string>
     */
    public static function built(Issue $issue): array
    {
        return array_values(array_diff(self::withPullRequest($issue), self::building($issue)));
    }

    /**
     * The repositories (lower case) a run builds the ticket in now.
     *
     * @return list<string>
     */
    public static function building(Issue $issue): array
    {
        return array_values(array_unique(array_map(
            fn (array $run): string => $run['repository'],
            AgentRuns::running($issue),
        )));
    }

    /**
     * The repositories (lower case) Claude was ever started in for the ticket.
     *
     * @return list<string>
     */
    public static function started(Issue $issue): array
    {
        $started = [];

        foreach ($issue->activities()->where('type', 'agent_started')->pluck('data') as $data) {
            $repository = is_array($data) && is_string($data['repository'] ?? null) ? strtolower($data['repository']) : null;

            if ($repository !== null && ! in_array($repository, $started, true)) {
                $started[] = $repository;
            }
        }

        return $started;
    }

    /**
     * The branch the ticket's newest run in the repository worked on: for a
     * split ticket the last part's, which holds the parts before it too.
     */
    public static function branch(Issue $issue, string $repository): ?string
    {
        $data = $issue->activities()
            ->where('type', 'agent_started')
            ->where('data->repository', strtolower($repository))
            ->orderByDesc('id')
            ->first()?->data;

        return is_string($data['branch'] ?? null) ? $data['branch'] : null;
    }

    /**
     * The repositories (lower case) with an open, draft or merged pull request
     * for the ticket.
     *
     * @return list<string>
     */
    public static function withPullRequest(Issue $issue): array
    {
        $open = $issue->pullRequests()
            ->whereIn('state', [PullRequestState::Open, PullRequestState::Draft, PullRequestState::Merged])
            ->pluck('repository')
            ->map(fn (mixed $repository): string => strtolower(Cast::string($repository)))
            ->all();

        return array_values(array_unique([...$open, ...$issue->mergedRepositories()]));
    }
}
