<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SendOrganizationInvitationAction;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Http\Requests\StoreProjectInvitationRequest;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ProjectInvitationController extends Controller
{
    /**
     * Give someone access to the project by email, from the project's own
     * members page. Someone already in the organization is added right away;
     * anyone else is invited as a guest of the organization who sees this
     * project only. Inviting new people into the organization stays with the
     * people who manage its members.
     */
    public function store(StoreProjectInvitationRequest $request, Project $project, SendOrganizationInvitationAction $invite): RedirectResponse
    {
        $this->authorize('manageMembers', $project);
        $organization = $project->organization;
        abort_if($organization === null, 404);
        $this->authorize('manageMembers', $organization);

        $email = Str::lower($request->string('email')->toString());
        $level = ProjectLevel::from($request->string('level')->toString());
        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null && $project->hasMember($existing)) {
            return back()->withErrors(['email' => __('They already have access to this project.')]);
        }

        if ($existing !== null && $organization->hasMember($existing)) {
            $project->members()->attach($existing->id, ['level' => $level->value]);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Member added.')]);

            return back();
        }

        $invite->handle($organization, $email, OrganizationRole::Guest, $project, $level, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitation sent.')]);

        return back();
    }
}
