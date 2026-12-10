<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Activity;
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
     * @return list<array{url: string, repository: string|null, started_at: Carbon, state: string|null, finished_at: Carbon|null}>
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
                'repository' => $run['repository'],
                'started_at' => $run['started_at'],
                'state' => $run['run_id'] === null ? null : ($end === null ? 'running' : ($end[0] !== '' ? $end[0] : 'finished')),
                'finished_at' => $end[1] ?? null,
            ];
        }, $runs);
    }
}
