<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PollGithubPullRequestsAction;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pull-requests:poll')]
#[Description('Attach pull requests to tickets for linked repositories that have no GitHub webhook')]
class PollPullRequestsCommand extends Command
{
    public function handle(PollGithubPullRequestsAction $poll): int
    {
        Project::query()
            ->notArchived()
            ->whereNotNull('github_repos')
            ->each(fn (Project $project) => $poll->handle($project));

        return self::SUCCESS;
    }
}
