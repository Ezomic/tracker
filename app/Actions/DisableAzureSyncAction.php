<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Project;

class DisableAzureSyncAction
{
    /**
     * Stop syncing. The issues stay as they are, and the stored settings stay
     * so switching back on needs no new token.
     */
    public function handle(Project $project): void
    {
        $project->azureSync()->update(['enabled' => false, 'requested_at' => null]);
    }
}
