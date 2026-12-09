<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DisableAzureSyncAction;
use App\Actions\RequestAzureSyncAction;
use App\Actions\SaveAzureSyncAction;
use App\Http\Requests\SaveAzureSyncRequest;
use App\Models\AzureSync;
use App\Models\Project;
use App\Services\AzureDevOps\AzureBoardsClient;
use App\Services\AzureDevOps\AzureSyncFailed;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProjectAzureSyncController extends Controller
{
    public function show(Project $project): Response
    {
        $this->authorize('manageAzureSync', $project);

        $sync = $project->azureSync()->first();
        [$available, $boardsError] = $this->availableBoards($sync);

        return Inertia::render('projects/AzureSync', [
            'project' => ['key' => $project->key, 'name' => $project->name],
            'settings' => [
                'enabled' => $sync->enabled ?? false,
                'push_enabled' => $sync->push_enabled ?? false,
                'push_status_only' => $sync->push_status_only ?? false,
                'organization' => $sync->organization ?? '',
                'azure_project' => $sync->azure_project ?? '',
                'boards' => array_column($sync->boards ?? [], 'team'),
                'default_board' => $sync?->default_board,
            ],
            'tokenSet' => $sync !== null,
            'availableBoards' => $available,
            'boardsError' => $boardsError,
            'pending' => $sync?->isPending() ?? false,
            'lastRun' => $this->lastRun($sync),
        ]);
    }

    public function update(SaveAzureSyncRequest $request, Project $project, SaveAzureSyncAction $save, DisableAzureSyncAction $disable): RedirectResponse
    {
        if ($request->boolean('enabled')) {
            $save->handle($project, $request->organization(), $request->azureProject(), $request->token(), $request->boards(), $request->defaultBoard(), $request->boolean('push_enabled'), $request->boolean('push_status_only'));
        } else {
            $disable->handle($project);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Azure Boards sync settings saved.')]);

        return to_route('projects.azure-sync.show', $project->key);
    }

    public function run(Project $project, RequestAzureSyncAction $action): RedirectResponse
    {
        $this->authorize('manageAzureSync', $project);

        $action->handle($project);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sync started.')]);

        return to_route('projects.azure-sync.show', $project->key);
    }

    /**
     * @return array{0: list<array{team: string, area: string}>, 1: string|null}
     */
    private function availableBoards(?AzureSync $sync): array
    {
        if ($sync === null || ! $sync->enabled) {
            return [[], null];
        }

        try {
            return [AzureBoardsClient::for($sync)->boards(), null];
        } catch (AzureSyncFailed $failed) {
            return [[], $failed->error->value];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastRun(?AzureSync $sync): ?array
    {
        if ($sync?->finished_at === null) {
            return null;
        }

        return [
            'status' => $sync->status?->value,
            'error' => $sync->error?->value,
            'finishedAt' => $sync->finished_at->toIso8601String(),
            'succeededAt' => $sync->succeeded_at?->toIso8601String(),
            'imported' => $sync->imported_count,
            'updated' => $sync->updated_count,
            'archived' => $sync->archived_count,
        ];
    }
}
