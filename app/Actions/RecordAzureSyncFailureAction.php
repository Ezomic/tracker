<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use App\Models\AzureSync;
use Illuminate\Support\Facades\Log;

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
            'failure_count' => $sync->failure_count + 1,
            'requested_at' => null,
            'finished_at' => now(),
        ]);

        // The status row keeps only the latest outcome, so the log is where a
        // failure the next run cleared up can still be found.
        Log::warning('Azure sync failed.', [
            'project' => $sync->project_id,
            'error' => $error->value,
            'failures_in_a_row' => $sync->failure_count,
        ]);

        return $sync;
    }
}
