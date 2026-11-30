<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use App\Models\DocsSync;
use Illuminate\Support\Facades\DB;

class RevokeDocsSyncAction
{
    /**
     * For a project outside the trusted organization: take away what was read
     * with the shared token. The notes are archived and the stored commit is
     * forgotten, so a project that returns gets them back on a full import.
     */
    public function handle(DocsSync $sync): DocsSync
    {
        return DB::transaction(function () use ($sync): DocsSync {
            $archived = $sync->project->notes()->whereNotNull('source_path')->delete();

            $sync->update([
                'head_sha' => null,
                'status' => DocsSyncStatus::Failed,
                'error' => DocsSyncError::OrganizationNotTrusted,
                'skipped' => null,
                'folder_missing' => false,
                'imported_count' => 0,
                'updated_count' => 0,
                'archived_count' => $archived,
                'requested_at' => null,
                'finished_at' => now(),
            ]);

            return $sync;
        });
    }
}
