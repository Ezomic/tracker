<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SyncAzureBoardsJob;
use App\Models\Project;
use Illuminate\Validation\ValidationException;

class RequestAzureSyncAction
{
    /**
     * Queue the same run the schedule makes.
     *
     * @throws ValidationException
     */
    public function handle(Project $project): void
    {
        $sync = $project->azureSync()->first();

        if ($sync === null || ! $sync->enabled) {
            throw ValidationException::withMessages(['sync' => __('Switch Azure Boards sync on first.')]);
        }

        $sync->update(['requested_at' => now()]);

        SyncAzureBoardsJob::dispatch($project);
    }
}
