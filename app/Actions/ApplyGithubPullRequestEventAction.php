<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Jobs\PreparePullRequestReviewJob;
use App\Jobs\StartNextAgentRunJob;
use App\Models\Issue;
use App\Models\PullRequest;
use App\Models\WorkflowState;
use App\Services\Integrations;
use App\Support\AgentPlan;
use App\Support\Cast;
use App\Support\GithubIssueLookup;
use App\Support\PullRequestPart;

class ApplyGithubPullRequestEventAction
{
    public function __construct(
        private readonly Integrations $integrations,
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

        $this->record($issue, $repository, $payload);

        if (in_array($action, ['opened', 'reopened'], true)) {
            // A ticket Claude builds in several repositories goes to review
            // once all of them are built; the last run to end moves it then.
            if (AgentPlan::readyForReview($issue, $repository)) {
                $this->moveTo($issue, IssueStatus::InReview);
            }

            $issue->forceFill(['github_pr_url' => $prUrl])->save();

            $issue->recordActivity('pr_opened', ['url' => $prUrl, 'repository' => $repository]);

            return;
        }

        if ($action === 'closed' && $merged === true) {
            $issue->forceFill(['github_pr_url' => $prUrl])->save();
            $issue->recordActivity('pr_merged', ['url' => $prUrl, 'repository' => $repository]);

            // One part of a split ticket: the later parts are still open.
            $part = PullRequestPart::from(data_get($payload, 'pull_request.body'));

            if ($part !== null && ! $part->isLast()) {
                return;
            }

            // Another pull request of the ticket is still open, or Claude still
            // builds part of it: the ticket is done only when all of it is merged.
            if ($issue->pullRequests()->whereIn('state', [PullRequestState::Open, PullRequestState::Draft])->exists()
                || AgentPlan::building($issue) !== []) {
                return;
            }

            $next = $this->nextStep($issue, $repository);

            if ($next !== null) {
                StartNextAgentRunJob::dispatch($issue, $next);

                return;
            }

            $this->moveTo($issue, IssueStatus::Done);
        }
    }

    /**
     * Keep the pull request's state as GitHub last reported it, for every
     * event about it: opened, drafted, ready, edited, closed or merged.
     *
     * @param  array<string, mixed>  $payload
     */
    private function record(Issue $issue, string $repository, array $payload): void
    {
        $number = data_get($payload, 'pull_request.number');
        $url = data_get($payload, 'pull_request.html_url');

        if (! is_int($number) || ! is_string($url)) {
            return;
        }

        $title = data_get($payload, 'pull_request.title');
        $sha = data_get($payload, 'pull_request.head.sha');
        $body = data_get($payload, 'pull_request.body');

        $pullRequest = PullRequest::query()->firstOrNew(['repository' => $repository, 'number' => $number]);
        $moved = $pullRequest->exists && is_string($sha) && $pullRequest->head_sha !== $sha;

        $pullRequest->fill([
            'issue_id' => $issue->id,
            'url' => $url,
            'title' => is_string($title) ? $title : null,
            'state' => $this->state($payload),
            'head_sha' => is_string($sha) ? $sha : $pullRequest->head_sha,
            'body' => is_string($body) ? $body : $pullRequest->body,
        ]);

        // A new commit is a new change: its checks and screenshots are new, and an approval of the old one does not carry over.
        if ($moved) {
            $pullRequest->forceFill(['checks' => null, 'screenshots_at' => null, 'merge_error' => null, 'approved_by' => null, 'approved_at' => null]);
        }

        $pullRequest->save();

        if ($pullRequest->isOpen() && in_array(data_get($payload, 'action'), ['opened', 'reopened', 'ready_for_review'], true)
            && $this->integrations->agent($issue->project)) {
            PreparePullRequestReviewJob::dispatch($pullRequest);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function state(array $payload): PullRequestState
    {
        if (data_get($payload, 'pull_request.merged') === true) {
            return PullRequestState::Merged;
        }

        if (data_get($payload, 'pull_request.state') === 'closed') {
            return PullRequestState::Closed;
        }

        return data_get($payload, 'pull_request.draft') === true
            ? PullRequestState::Draft
            : PullRequestState::Open;
    }

    /**
     * The repository Claude goes on in, for a ticket Claude builds in several
     * repositories, when this merge finished one step of that plan and one is
     * left that has nothing open: a ticket started before repositories were
     * started side by side, or a step whose run ended without a pull request.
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
