<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\StartStartableAgentRunsAction;
use App\Models\Project;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProjectAgentRunController extends Controller
{
    public function store(Request $request, Project $project, StartStartableAgentRunsAction $action, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $project);

        $repository = $project->agentRepository();

        abort_unless($integrations->agent($project) && $repository !== null, 403);

        ['started' => $started, 'failed' => $failed] = $action->handle($project, $this->currentUser($request), $repository);

        if ($failed !== []) {
            Inertia::flash('toast', ['type' => 'error', 'message' => trans_choice('Claude is starting on :started ticket. Not started: :failed.|Claude is starting on :started tickets. Not started: :failed.', count($started), [
                'started' => count($started),
                'failed' => implode(', ', $failed),
            ])]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('Claude is starting on :count ticket.|Claude is starting on :count tickets.', count($started), ['count' => count($started)])]);

        return back();
    }
}
