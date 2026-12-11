<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\WatchPullRequestAction;
use App\Models\PullRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class WatchPullRequestJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public PullRequest $pullRequest)
    {
        $this->afterCommit();
    }

    public function handle(WatchPullRequestAction $action): void
    {
        $action->handle($this->pullRequest->fresh() ?? $this->pullRequest);
    }
}
