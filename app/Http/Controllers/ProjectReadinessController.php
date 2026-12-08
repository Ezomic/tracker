<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SetReadinessAutoAction;
use App\Http\Requests\UpdateReadinessAutoRequest;
use App\Models\Project;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;

class ProjectReadinessController extends Controller
{
    public function update(UpdateReadinessAutoRequest $request, Project $project, SetReadinessAutoAction $action, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $project);

        abort_unless($integrations->readinessCheck($project->organization), 403);

        $action->handle($project, $request->boolean('enabled'));

        return back();
    }
}
