<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Issue;
use App\Services\GitHub\GitHubActionsClient;
use App\Support\AgentRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class IssueAgentProgressController extends Controller
{
    /** The page asks every few seconds; GitHub is asked at most this often per run. */
    private const int CACHE_SECONDS = 8;

    /**
     * The run building the ticket and where it is: its jobs and their steps as
     * GitHub reports them. The steps are null when GitHub cannot be read.
     */
    public function __invoke(Issue $issue, GitHubActionsClient $github): JsonResponse
    {
        $this->authorize('view', $issue);

        $run = AgentRuns::active($issue);

        if ($run === null) {
            return response()->json(['run' => null, 'jobs' => []]);
        }

        $jobs = Cache::remember(
            "agent-progress:{$run['repository']}:{$run['run_id']}",
            self::CACHE_SECONDS,
            fn (): ?array => $github->jobs($run['repository'], $run['run_id']),
        );

        return response()->json([
            'run' => [
                'url' => $run['url'],
                'repository' => $run['repository'],
                'startedAt' => $run['started_at']->toIso8601String(),
            ],
            'jobs' => $jobs,
        ]);
    }
}
