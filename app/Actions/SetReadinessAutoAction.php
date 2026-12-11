<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Project;

class SetReadinessAutoAction
{
    /**
     * Switch automatic checks on or off. Switching on checks the open tickets
     * once, newest first; the daily budget decides how far that gets today.
     */
    public function handle(Project $project, bool $enabled): void
    {
        $project->forceFill(['readiness_auto' => $enabled])->save();

        if (! $enabled) {
            return;
        }

        $project->issues()
            ->notArchived()
            ->where('status', '!=', IssueStatus::Done)
            ->whereDoesntHave('children')
            ->orderByDesc('number')
            ->lazy()
            ->each(fn (Issue $issue) => CheckIssueReadinessJob::dispatch($issue, 0));
    }
}
