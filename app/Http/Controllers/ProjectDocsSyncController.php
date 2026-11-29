<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DisableDocsSyncAction;
use App\Actions\RequestDocsSyncAction;
use App\Actions\SaveDocsSyncAction;
use App\Http\Requests\SaveDocsSyncRequest;
use App\Models\DocsSync;
use App\Models\Project;
use App\Services\GitHub\GitHubDocsClient;
use App\Support\GitHubRepository;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProjectDocsSyncController extends Controller
{
    public function show(Project $project, GitHubDocsClient $github): Response
    {
        $this->authorize('manageDocsSync', $project);

        $sync = $project->docsSync()->first();
        $repositories = GitHubRepository::linkedTo($project);

        return Inertia::render('projects/DocsSync', [
            'project' => ['key' => $project->key, 'name' => $project->name],
            'configured' => $github->configured(),
            'repositories' => $repositories,
            'settings' => [
                'enabled' => $sync->enabled ?? false,
                'repository' => $sync !== null && in_array($sync->repository, $repositories, true)
                    ? $sync->repository
                    : ($repositories[0] ?? ''),
                'folder' => $sync->folder ?? DocsSync::DEFAULT_FOLDER,
            ],
            'pending' => $sync?->isPending() ?? false,
            'lastRun' => $this->lastRun($sync),
        ]);
    }

    public function update(SaveDocsSyncRequest $request, Project $project, SaveDocsSyncAction $save, DisableDocsSyncAction $disable): RedirectResponse
    {
        if ($request->boolean('enabled')) {
            $save->handle($project, $request->repository(), $request->folder());
        } else {
            $disable->handle($project);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Docs sync settings saved.')]);

        return to_route('projects.docs-sync.show', $project->key);
    }

    public function run(Project $project, RequestDocsSyncAction $action): RedirectResponse
    {
        $this->authorize('manageDocsSync', $project);

        $action->handle($project);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sync started.')]);

        return to_route('projects.docs-sync.show', $project->key);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastRun(?DocsSync $sync): ?array
    {
        if ($sync?->finished_at === null) {
            return null;
        }

        $skipped = [];

        foreach ($sync->skipped ?? [] as $path => $reason) {
            $skipped[] = ['path' => $path, 'reason' => $reason];
        }

        return [
            'status' => $sync->status?->value,
            'error' => $sync->error?->value,
            'finishedAt' => $sync->finished_at->toIso8601String(),
            'succeededAt' => $sync->succeeded_at?->toIso8601String(),
            'imported' => $sync->imported_count,
            'updated' => $sync->updated_count,
            'archived' => $sync->archived_count,
            'skipped' => $skipped,
        ];
    }
}
