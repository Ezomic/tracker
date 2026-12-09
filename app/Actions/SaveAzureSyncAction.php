<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AzureSync;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class SaveAzureSyncAction
{
    /**
     * Switch sync on. A null token keeps the stored one. Pointing at another
     * organization or project forgets the watermark, so the next run reads
     * everything.
     *
     * @param  list<array{team: string, area: string}>  $boards
     */
    public function handle(Project $project, string $organization, string $azureProject, ?string $token, array $boards, ?string $defaultBoard, bool $push = false, bool $statusOnly = false): AzureSync
    {
        return DB::transaction(function () use ($project, $organization, $azureProject, $token, $boards, $defaultBoard, $push, $statusOnly): AzureSync {
            $sync = $project->azureSync()->firstOrNew();
            $sync->fill([
                'enabled' => true,
                'push_enabled' => $push,
                'push_status_only' => $statusOnly,
                'organization' => $organization,
                'azure_project' => $azureProject,
                'boards' => $boards,
                'default_board' => $defaultBoard,
            ]);

            if ($token !== null) {
                $sync->token = $token;
            }

            if ($sync->isDirty(['organization', 'azure_project', 'boards'])) {
                $sync->watermark = null;
            }

            $sync->save();

            return $sync;
        });
    }
}
