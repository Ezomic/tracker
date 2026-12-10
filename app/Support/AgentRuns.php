<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Activity;
use App\Models\Issue;
use Illuminate\Support\Carbon;

/**
 * The dev agent runs of a ticket, read from its timeline: each start, and how
 * the run with the same id ended. A run started before the tracker kept run
 * ids has no state.
 */
final class AgentRuns
{
    public const array TYPES = ['agent_started', 'agent_finished'];

    /**
     * @param  iterable<Activity>  $activities  the ticket's timeline, oldest first
     * @return list<array{url: string, run_id: int|null, repository: string|null, started_at: Carbon, state: string|null, finished_at: Carbon|null}>
     */
    public static function from(iterable $activities): array
    {
        $runs = [];
        $finished = [];

        foreach ($activities as $activity) {
            $data = $activity->data ?? [];
            $runId = is_int($data['run_id'] ?? null) ? $data['run_id'] : null;

            if ($activity->type === 'agent_finished' && $runId !== null) {
                $finished[$runId] = [Cast::string($data['conclusion'] ?? ''), $activity->created_at];
            }

            if ($activity->type === 'agent_started' && is_string($data['url'] ?? null)) {
                $runs[] = [
                    'url' => $data['url'],
                    'run_id' => $runId,
                    'repository' => $runId !== null && is_string($data['repository'] ?? null) ? $data['repository'] : null,
                    'started_at' => $activity->created_at,
                ];
            }
        }

        return array_map(function (array $run) use ($finished): array {
            $end = $run['run_id'] === null ? null : ($finished[$run['run_id']] ?? null);

            return [
                'url' => $run['url'],
                'run_id' => $run['run_id'],
                'repository' => $run['repository'],
                'started_at' => $run['started_at'],
                'state' => $run['run_id'] === null ? null : ($end === null ? 'running' : ($end[0] !== '' ? $end[0] : 'finished')),
                'finished_at' => $end[1] ?? null,
            ];
        }, $runs);
    }

    /**
     * The run building the ticket now: the newest that has not ended, unless it
     * started longer ago than any run can last (its end was missed).
     *
     * @return array{url: string, run_id: int, repository: string, started_at: Carbon}|null
     */
    public static function active(Issue $issue): ?array
    {
        $runs = self::from($issue->activities()->whereIn('type', self::TYPES)->orderBy('created_at')->orderBy('id')->get());
        $last = end($runs);

        if ($last === false || $last['state'] !== 'running' || $last['run_id'] === null || $last['repository'] === null
            || $last['started_at']->lt(now()->subHours(self::ACTIVE_HOURS))) {
            return null;
        }

        return ['url' => $last['url'], 'run_id' => $last['run_id'], 'repository' => $last['repository'], 'started_at' => $last['started_at']];
    }

    /** No run lasts longer: the workflow's jobs time out well within this. */
    public const int ACTIVE_HOURS = 3;

    /** Why the ticket cannot be changed or started again while a run builds it. */
    public static function busyMessage(): string
    {
        return __('Claude is building this ticket. Wait until its run has ended.');
    }
}
