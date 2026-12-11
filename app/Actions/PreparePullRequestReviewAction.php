<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\IssueChatMessage;
use App\Models\PullRequest;
use App\Services\GitHub\GitHubActionsClient;
use App\Services\Integrations;
use App\Services\Review\PullRequestSummarizer;
use App\Services\Review\PullRequestSummaryFailed;
use App\Support\ClaudeUsageTag;
use App\Support\PullRequestRisk;

class PreparePullRequestReviewAction
{
    /** How much of the pull request text Claude reads. */
    private const int MAX_BODY = 20000;

    public function __construct(
        private readonly GitHubActionsClient $github,
        private readonly PullRequestSummarizer $summarizer,
        private readonly Integrations $integrations,
    ) {}

    /**
     * Once per pull request: why it needs the owner's eye, from the files it
     * changes, and a message in the ticket's chat that says in plain words
     * what it built, with the button to approve it.
     */
    public function handle(PullRequest $pullRequest): void
    {
        if ($pullRequest->summarized_at !== null || ! $pullRequest->isOpen()) {
            return;
        }

        $issue = $pullRequest->issue;
        $files = $this->github->pullRequestFiles($pullRequest->repository, $pullRequest->number);

        $pullRequest->forceFill([
            'risk' => $files === null ? ['unknown'] : PullRequestRisk::reasons($pullRequest->repository, $files),
            'summarized_at' => now(),
        ])->save();

        $issue->chatMessages()->create([
            'role' => IssueChatMessage::CLAUDE,
            'body' => $this->summary($pullRequest) ?? __('Pull request #:number is ready for your review.', ['number' => $pullRequest->number]),
            'pull_request_id' => $pullRequest->id,
        ]);
    }

    private function summary(PullRequest $pullRequest): ?string
    {
        $issue = $pullRequest->issue;

        if (! $this->integrations->claude($issue->project)) {
            return null;
        }

        $ticket = "# {$issue->identifier} {$issue->title}\n\n".($issue->description ?? '');
        $text = ($pullRequest->title ?? '')."\n\n".mb_substr($pullRequest->body ?? '', 0, self::MAX_BODY);

        try {
            return $this->summarizer->summarize($ticket, $text, ClaudeUsageTag::for(ClaudeUsageTag::REVIEW, $issue->project));
        } catch (PullRequestSummaryFailed) {
            return null;
        }
    }
}
