<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use App\Models\AzureSync;

class RecordAzureSyncFailureAction
{
    /**
     * The watermark and the time of the last success stay, so the next run
     * picks up where the last good one ended. Null when sync was switched off
     * while the run was going.
     */
    public function handle(AzureSync $started, AzureSyncError $error): ?AzureSync
    {
        $sync = AzureSync::query()->find($started->id);

        if ($sync === null || ! $sync->enabled) {
            return null;
        }

        $sync->update([
            'status' => AzureSyncStatus::Failed,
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
