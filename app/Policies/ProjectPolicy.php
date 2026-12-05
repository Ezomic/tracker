<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function view(User $user, Project $project): bool
    {
        return $project->effectiveLevel($user) !== null;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Project $project): bool
    {
        return $this->atLeast($user, $project, ProjectLevel::Admin);
    }

    public function manageMembers(User $user, Project $project): bool
    {
        return $this->atLeast($user, $project, ProjectLevel::Admin);
    }

    public function manageNotion(User $user, Project $project): bool
    {
        return $this->atLeast($user, $project, ProjectLevel::Admin);
    }

    public function delete(User $user, Project $project): bool
    {
        return $this->atLeast($user, $project, ProjectLevel::Admin);
    }

    /**
     * Pulls repository contents in with the shared token. Only members of the
     * project's organization qualify: guests and people who left stay out
     * whatever they are granted. Whether the organization may use the token at
     * all is TrustedOrganization's question.
     */
    public function manageDocsSync(User $user, Project $project): bool
    {
        $role = $project->organization?->roleFor($user);

        return $role !== null
            && $role !== OrganizationRole::Guest
            && $this->atLeast($user, $project, ProjectLevel::Admin);
    }

    public function createIssue(User $user, Project $project): bool
    {
        return $this->atLeast($user, $project, ProjectLevel::Write);
    }

    private function atLeast(User $user, Project $project, ProjectLevel $level): bool
    {
        return $project->effectiveLevel($user)?->atLeast($level) ?? false;
    }
}
