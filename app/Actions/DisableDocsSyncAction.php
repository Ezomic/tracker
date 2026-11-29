<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;
use Illuminate\Support\Facades\DB;

class DisableDocsSyncAction
{
    /**
     * Switch sync off and archive the notes it created: nothing would keep them
     * current, and they cannot be removed by hand.
     */
    public function handle(Project $project): void
    {
        DB::transaction(function () use ($project): void {
            $sync = $project->docsSync()->first();

            if ($sync === null) {
                return;
            }

            $sync->update([
                'enabled' => false,
                'head_sha' => null,
                'status' => null,
                'error' => null,
                'skipped' => null,
                'folder_missing' => false,
                'imported_count' => 0,
                'updated_count' => 0,
                'archived_count' => 0,
                'requested_at' => null,
                'finished_at' => null,
                'succeeded_at' => null,
            ]);

            $project->notes()->whereNotNull('source_path')->delete();
        });
    }
}
