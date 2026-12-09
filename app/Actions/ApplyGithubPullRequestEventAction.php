<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Jobs\StartNextAgentRunJob;
use App\Models\Issue;
use App\Models\WorkflowState;
use App\Support\Cast;
use App\Support\GithubIssueLookup;

class ApplyGithubPullRequestEventAction
{
    public function __construct(
        private readonly MoveIssueToStateAction $move = new MoveIssueToStateAction,
        private readonly ResolveWorkflowStateAction $resolve = new ResolveWorkflowStateAction,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload): void
    {
        $issue = GithubIssueLookup::forBranch(
            data_get($payload, 'pull_request.head.ref'),
            data_get($payload, 'repository.full_name'),
        );

        if ($issue === null) {
            return;
        }

        $action = data_get($payload, 'action');
        $merged = data_get($payload, 'pull_request.merged', false);
        $prUrl = data_get($payload, 'pull_request.html_url');
        // forBranch found the issue, so the repository is a linked one's name.
        $repository = strtolower(Cast::string(data_get($payload, 'repository.full_name')));

        if (in_array($action, ['opened', 'reopened'], true)) {
            $this->moveTo($issue, IssueStatus::InReview);
            $issue->forceFill(['github_pr_url' => $prUrl])->save();

            $issue->recordActivity('pr_opened', ['url' => $prUrl, 'repository' => $repository]);

            return;
        }

        if ($action === 'closed' && $merged === true) {
            $issue->forceFill(['github_pr_url' => $prUrl])->save();
            $issue->recordActivity('pr_merged', ['url' => $prUrl, 'repository' => $repository]);

            $next = $this->nextStep($issue, $repository);

            if ($next !== null) {
                StartNextAgentRunJob::dispatch($issue, $next);

                return;
            }

            $this->moveTo($issue, IssueStatus::Done);
        }
    }

    /**
     * The repository Claude goes on in, for a ticket Claude builds in several
     * repositories in order (an API before the screen that calls it), when
     * this merge finished one step of that plan and another is left.
     */
    private function nextStep(Issue $issue, string $merged): ?string
    {
        $plan = array_map(strtolower(...), $issue->agentRepositoryPlan());

        if (count($plan) < 2 || ! in_array($merged, $plan, true)
            || ! $issue->activities()->where('type', 'agent_started')->exists()) {
            return null;
        }

        return $issue->nextAgentRepository();
    }

    /**
     * Through the lane when the project has one, so the board column, the
     * status and closed_at move together. A project with no type or no lane
     * for this status keeps writing the status alone.
     */
    private function moveTo(Issue $issue, IssueStatus $status): void
    {
        $state = $this->resolve->handle($issue->project, $status);

        if ($state instanceof WorkflowState) {
            $this->move->handle($issue, $state);

            return;
        }

        $issue->forceFill([
            'status' => $status,
            'closed_at' => $status === IssueStatus::Done ? now() : null,
        ])->save();
    }
}
