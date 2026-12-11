<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\WatchPullRequestAction;
use App\Enums\PullRequestState;
use App\Models\PullRequest;
use App\Services\Integrations;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pull-requests:watch')]
#[Description('Follow open pull requests: their checks, screenshots, and merging the approved ones')]
class WatchPullRequestsCommand extends Command
{
    public function handle(WatchPullRequestAction $watch, Integrations $integrations): int
    {
        PullRequest::query()
            ->where('state', PullRequestState::Open)
            ->whereNotNull('head_sha')
            ->with('issue.project')
            ->each(function (PullRequest $pullRequest) use ($watch, $integrations): void {
                // The agent token reads only the trusted organization's repositories.
                if ($integrations->agent($pullRequest->issue->project)) {
                    $watch->handle($pullRequest);
                }
            });

        return self::SUCCESS;
    }
}
