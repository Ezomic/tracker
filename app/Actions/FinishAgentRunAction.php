<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Jobs\StartNextAgentRunJob;
use App\Jobs\StartNextPartJob;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\WorkflowState;
use App\Services\GitHub\GitHubActionsClient;
use App\Support\AgentPlan;
use App\Support\Cast;
use App\Support\PullRequestPart;

class FinishAgentRunAction
{
    /** The longest handover text kept in the comment. */
    public const int TEXT_MAX = 20000;

    public const string AUTHOR = 'Claude';

    public function __construct(
        private readonly GitHubActionsClient $github,
        private readonly MoveIssueToStateAction $move = new MoveIssueToStateAction,
        private readonly ResolveWorkflowStateAction $resolve = new ResolveWorkflowStateAction,
    ) {}

    /**
     * A Claude run started from the tracker has ended. A run that opened a pull
     * request already moved the ticket on through the pull request webhook,
     * unless another repository of the ticket was still being built then. A
     * run that built its repository's work starts the repositories that waited
     * on it, and moves the ticket to review once every one has a pull request.
     * One that ended without one leaves the ticket in progress with nothing
     * working on it, so its notes go on the ticket as a comment, and a ticket
     * the run took out of the backlog goes back there when nothing else of it
     * waits for review or is being built.
     */
    public function handle(string $repository, int $runId, string $conclusion, string $url): void
    {
        $started = Activity::query()
            ->where('type', 'agent_started')
            ->where('data->run_id', $runId)
            ->where('data->repository', strtolower($repository))
            ->first();
        $issue = $started?->issue;

        if ($started === null || $issue === null || $this->alreadyFinished($issue, $runId)) {
            return;
        }

        $issue->recordActivity('agent_finished', ['url' => $url, 'run_id' => $runId, 'conclusion' => $conclusion]);
        StartAgentRunAction::release($issue, $repository);

        if ($conclusion === 'success') {
            if (! $this->nextPart($issue, $repository, $runId, $started)) {
                $this->goOn($issue, $repository);
            }

            return;
        }

        if ($issue->status !== IssueStatus::InProgress || ! $this->latest($issue, $started, $repository)) {
            return;
        }

        $this->comment($issue, $repository, $runId, $url);

        if (($started->data['moved'] ?? false) === true && AgentPlan::idle($issue)) {
            $this->backToBacklog($issue);
        }
    }

    /**
     * This repository's work is built: start the repositories that waited on
     * it, or, when none is left to start or build, put the ticket up for
     * review. Only while the ticket is being worked on, and only for a run
     * in one of the plan's repositories.
     */
    private function goOn(Issue $issue, string $repository): void
    {
        $plan = array_map(strtolower(...), $issue->agentRepositoryPlan());

        if ($issue->status !== IssueStatus::InProgress || ! in_array(strtolower($repository), $plan, true)) {
            return;
        }

        $startable = AgentPlan::startable($issue);

        foreach ($startable as $next) {
            StartNextAgentRunJob::dispatch($issue, $next);
        }

        if ($startable === [] && AgentPlan::readyForReview($issue)) {
            $this->moveTo($issue, IssueStatus::InReview);
        }
    }

    /**
     * A run that built one part of a split ticket starts the next part right
     * away, on its own branch on top of this one, so all parts are ready for
     * review without anyone starting each. Its pull request text says which
     * part it was. Only once per part, only while the ticket is being worked
     * on (a ticket put back in the backlog stops the series), and only for the
     * part this run's branch is for, so a wrong text cannot loop. True when
     * a next part follows, so this repository's work is not built yet.
     */
    private function nextPart(Issue $issue, string $repository, int $runId, Activity $started): bool
    {
        $branch = $started->data['branch'] ?? null;

        if (! is_string($branch) || ! in_array($issue->status, [IssueStatus::InProgress, IssueStatus::InReview], true)) {
            return false;
        }

        $ticketBranch = StartAgentRunAction::names($issue)[1];
        $current = $this->partOf($branch, $ticketBranch);
        $text = $this->github->artifactFile($repository, $runId, GitHubActionsClient::HANDOVER, 'pr.md', self::TEXT_MAX);

        if ($text === null) {
            $issue->recordActivity('agent_next_failed', ['repository' => strtolower($repository), 'reason' => 'no-handover']);

            return false;
        }

        $part = PullRequestPart::from($text);

        if ($part === null || $part->isLast() || $part->number !== $current) {
            return false;
        }

        $next = "{$ticketBranch}-part".($part->number + 1);
        $alreadyStarted = $issue->activities()
            ->where('type', 'agent_started')
            ->where('data->branch', $next)
            ->exists();

        if (! $alreadyStarted) {
            StartNextPartJob::dispatch($issue, $repository, $next, $branch, $part->number + 1);
        }

        return true;
    }

    /** Which part a branch is for: 1 for the ticket's own, n for "-part<n>", 0 for any other. */
    private function partOf(string $branch, string $ticketBranch): int
    {
        if ($branch === $ticketBranch) {
            return 1;
        }

        return preg_match('/^'.preg_quote($ticketBranch, '/').'-part([2-9]|1\d|20)$/', $branch, $matches) === 1 ? (int) $matches[1] : 0;
    }

    /** GitHub delivers a webhook again when the first answer was slow. */
    private function alreadyFinished(Issue $issue, int $runId): bool
    {
        return $issue->activities()
            ->where('type', 'agent_finished')
            ->where('data->run_id', $runId)
            ->exists();
    }

    /** A newer start in the repository owns it now, even when this older run ends after it. */
    private function latest(Issue $issue, Activity $started, string $repository): bool
    {
        $newest = $issue->activities()
            ->where('type', 'agent_started')
            ->where('data->repository', strtolower($repository))
            ->orderByDesc('id')
            ->value('id');

        return Cast::int($newest) === $started->id;
    }

    private function comment(Issue $issue, string $repository, int $runId, string $url): void
    {
        $text = $this->github->artifactFile($repository, $runId, GitHubActionsClient::HANDOVER, 'pr.md', self::TEXT_MAX);
        $text = $text === null ? '' : trim($text);

        $body = $text === ''
            ? __('Claude stopped without opening a pull request and left no notes. See [the run on GitHub](:url) for what happened.', ['url' => $url])
            : __('Claude stopped without opening a pull request. Its notes, from [the run on GitHub](:url):', ['url' => $url])."\n\n---\n\n".$text;

        $issue->comments()->create([
            'user_id' => null,
            'author_name' => self::AUTHOR,
            'body' => $body,
        ]);
    }

    /** Through the lane when the project has one, as the start moved it. */
    private function backToBacklog(Issue $issue): void
    {
        $this->moveTo($issue, IssueStatus::Backlog);
    }

    private function moveTo(Issue $issue, IssueStatus $status): void
    {
        $state = $this->resolve->handle($issue->project, $status);

        if ($state instanceof WorkflowState) {
            $this->move->handle($issue, $state);

            return;
        }

        $issue->forceFill(['status' => $status])->save();
    }
}
