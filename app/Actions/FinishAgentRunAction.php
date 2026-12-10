<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Jobs\StartNextPartJob;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\WorkflowState;
use App\Services\GitHub\GitHubActionsClient;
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
     * request already moved the ticket on through the pull request webhook. One
     * that ended without one leaves the ticket in progress with nothing working
     * on it, so its notes go on the ticket as a comment, and a ticket the run
     * took out of the backlog goes back there.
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
        StartAgentRunAction::release($issue);

        if ($conclusion === 'success') {
            $this->nextPart($issue, $repository, $runId, $started);

            return;
        }

        if ($issue->status !== IssueStatus::InProgress || ! $this->latest($issue, $started)) {
            return;
        }

        $this->comment($issue, $repository, $runId, $url);

        if (($started->data['moved'] ?? false) === true) {
            $this->backToBacklog($issue);
        }
    }

    /**
     * A run that built one part of a split ticket starts the next part right
     * away, on its own branch on top of this one, so all parts are ready for
     * review without anyone starting each. Its pull request text says which
     * part it was. Only once per part, only while the ticket is being worked
     * on (a ticket put back in the backlog stops the series), and only for the
     * part this run's branch is for, so a wrong text cannot loop.
     */
    private function nextPart(Issue $issue, string $repository, int $runId, Activity $started): void
    {
        $branch = $started->data['branch'] ?? null;

        if (! is_string($branch) || ! in_array($issue->status, [IssueStatus::InProgress, IssueStatus::InReview], true)) {
            return;
        }

        $ticketBranch = StartAgentRunAction::names($issue)[1];
        $current = $this->partOf($branch, $ticketBranch);
        $text = $this->github->artifactFile($repository, $runId, GitHubActionsClient::HANDOVER, 'pr.md', self::TEXT_MAX);

        if ($text === null) {
            $issue->recordActivity('agent_next_failed', ['repository' => strtolower($repository), 'reason' => 'no-handover']);

            return;
        }

        $part = PullRequestPart::from($text);

        if ($part === null || $part->isLast() || $part->number !== $current) {
            return;
        }

        $next = "{$ticketBranch}-part".($part->number + 1);
        $alreadyStarted = $issue->activities()
            ->where('type', 'agent_started')
            ->where('data->branch', $next)
            ->exists();

        if (! $alreadyStarted) {
            StartNextPartJob::dispatch($issue, $repository, $next, $branch, $part->number + 1);
        }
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

    /** A newer start owns the ticket now, even when this older run ends after it. */
    private function latest(Issue $issue, Activity $started): bool
    {
        $newest = $issue->activities()
            ->where('type', 'agent_started')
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
        $state = $this->resolve->handle($issue->project, IssueStatus::Backlog);

        if ($state instanceof WorkflowState) {
            $this->move->handle($issue, $state);

            return;
        }

        $issue->forceFill(['status' => IssueStatus::Backlog])->save();
    }
}
