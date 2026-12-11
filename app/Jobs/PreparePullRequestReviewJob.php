<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\PreparePullRequestReviewAction;
use App\Models\PullRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PreparePullRequestReviewJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public PullRequest $pullRequest)
    {
        $this->afterCommit();
    }

    public function handle(PreparePullRequestReviewAction $action): void
    {
        $action->handle($this->pullRequest->fresh() ?? $this->pullRequest);
    }
}
