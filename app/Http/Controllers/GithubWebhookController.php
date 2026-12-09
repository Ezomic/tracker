<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ApplyGithubPullRequestEventAction;
use App\Actions\RecordPushedCommitsAction;
use App\Jobs\FinishAgentRunJob;
use App\Services\GitHub\GitHubActionsClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class GithubWebhookController extends Controller
{
    public function handle(
        Request $request,
        ApplyGithubPullRequestEventAction $pullRequests,
        RecordPushedCommitsAction $pushes,
    ): Response {
        $event = $request->header('X-GitHub-Event');
        $payload = $request->json()->all();

        if ($event === 'pull_request') {
            $pullRequests->handle($payload);
        }

        if ($event === 'push') {
            $pushes->handle($payload);
        }

        if ($event === 'workflow_run') {
            $this->finishAgentRun($payload);
        }

        return response()->noContent();
    }

    /**
     * Only the end of a claude-ticket run counts. Which ticket it was is found
     * by the run id the start recorded, never by what the payload claims.
     *
     * @param  array<string, mixed>  $payload
     */
    private function finishAgentRun(array $payload): void
    {
        $repository = data_get($payload, 'repository.full_name');
        $runId = data_get($payload, 'workflow_run.id');
        $conclusion = data_get($payload, 'workflow_run.conclusion');
        $url = data_get($payload, 'workflow_run.html_url');
        $path = data_get($payload, 'workflow_run.path');

        if (data_get($payload, 'action') !== 'completed'
            || ! is_string($repository) || ! is_int($runId) || ! is_string($conclusion) || ! is_string($url)
            || $path !== '.github/workflows/'.GitHubActionsClient::WORKFLOW) {
            return;
        }

        FinishAgentRunJob::dispatch($repository, $runId, $conclusion, $url);
    }
}
