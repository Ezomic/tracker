<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use App\Models\DocsSync;

class RecordDocsSyncFailureAction
{
    /**
     * The stored commit, the skipped files and the time of the last success
     * stay, so the next run picks up where the last good one ended. Null when
     * sync was switched off or pointed elsewhere while the run was going, or
     * another run has since moved the notes to a different commit.
     */
    public function handle(DocsSync $started, DocsSyncError $error): ?DocsSync
    {
        $sync = DocsSync::query()->find($started->id);

        if ($sync === null
            || ! $sync->enabled
            || $sync->repository !== $started->repository
            || $sync->folder !== $started->folder
            || $sync->head_sha !== $started->head_sha) {
            return null;
        }

        $sync->update([
            'status' => DocsSyncStatus::Failed,
            'error' => $error,
            'imported_count' => 0,
            'updated_count' => 0,
            'archived_count' => 0,
            'requested_at' => null,
            'finished_at' => now(),
        ]);

        return $sync;
    }
}
