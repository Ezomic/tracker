<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\IssueChatMessage;
use App\Models\PullRequest;
use App\Models\User;

class ApprovePullRequestAction
{
    public function __construct(private readonly WatchPullRequestAction $watch) {}

    /**
     * The owner approves the pull request: it merges as soon as its checks
     * pass, right away when they already do.
     */
    public function handle(PullRequest $pullRequest, User $user): void
    {
        $pullRequest->forceFill(['approved_by' => $user->id, 'approved_at' => now(), 'merge_error' => null])->save();

        $pullRequest->issue->chatMessages()->create([
            'user_id' => $user->id,
            'role' => IssueChatMessage::PERSON,
            'body' => __('Approved pull request #:number.', ['number' => $pullRequest->number]),
            'pull_request_id' => $pullRequest->id,
        ]);

        $this->watch->handle($pullRequest);
    }
}
