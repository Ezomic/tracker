<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAgentAutoStartRequest;
use App\Models\Project;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;

class ProjectAgentAutoStartController extends Controller
{
    /**
     * Switch starting Claude by itself on or off. Runs start in the name of
     * whoever switched it on last.
     */
    public function update(UpdateAgentAutoStartRequest $request, Project $project, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $project);
        abort_unless($integrations->agent($project), 403);

        $enabled = $request->boolean('enabled');

        $project->forceFill([
            'agent_auto_start' => $enabled,
            'agent_auto_start_by' => $enabled ? $this->currentUser($request)->id : $project->agent_auto_start_by,
            'agent_max_running' => $request->integer('max_running', $project->agent_max_running),
            'auto_merge_low_risk' => $request->has('auto_merge') ? $request->boolean('auto_merge') : $project->auto_merge_low_risk,
        ])->save();

        return back();
    }
}
