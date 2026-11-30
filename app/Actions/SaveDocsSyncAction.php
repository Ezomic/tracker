<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\DocsSync;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class SaveDocsSyncAction
{
    /**
     * Switch sync on, pointed at one folder of one repository. Pointing it
     * elsewhere forgets the stored commit, so the next run reads everything.
     */
    public function handle(Project $project, string $repository, string $folder): DocsSync
    {
        return DB::transaction(function () use ($project, $repository, $folder): DocsSync {
            $sync = $project->docsSync()->firstOrNew();
            $sync->fill(['enabled' => true, 'repository' => $repository, 'folder' => $folder]);

            if ($sync->isDirty(['repository', 'folder'])) {
                $sync->fill(['head_sha' => null, 'skipped' => null, 'folder_missing' => false]);
            }

            $sync->save();

            return $sync;
        });
    }
}
