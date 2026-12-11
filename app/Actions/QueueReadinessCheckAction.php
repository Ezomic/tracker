<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Project;

class QueueReadinessCheckAction
{
    /**
     * After an edit to what a check reads, check the ticket again once it is
     * quiet, when its project has automatic checks on.
     */
    public function handle(Issue $issue): void
    {
        // Read fresh: the issue may hold a project loaded before the switch moved.
        // Epics are never checked: their sub-issues are.
        if ($issue->isEpic() || ! Project::query()->whereKey($issue->project_id)->where('readiness_auto', true)->where('claude_enabled', true)->exists()) {
            return;
        }

        CheckIssueReadinessJob::touched($issue);
        CheckIssueReadinessJob::dispatch($issue);
    }
}
