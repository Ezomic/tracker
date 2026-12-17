<?php

declare(strict_types=1);

namespace App\Support\BuildStatus;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\TrustedOrganization;

/**
 * Who sees the build status: the trusted organization's members, not its
 * guests. The runners and runs are that organization's; a guest only sees the
 * projects granted to them.
 */
final class BuildStatusAccess
{
    public static function allows(User $user): bool
    {
        $trusted = TrustedOrganization::id();
        $organization = $trusted === null ? null : Organization::query()->find($trusted);
        $role = $organization?->roleFor($user);

        return $role !== null && $role !== OrganizationRole::Guest;
    }
}
