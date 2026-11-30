<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;

/**
 * The one organization whose projects may read repositories with the shared docs
 * token. It is decided by where a project sits, never by who is asking: every
 * account owns an organization of its own. Unset or unreadable trusts nobody.
 */
final class TrustedOrganization
{
    public static function id(): ?int
    {
        $value = config('services.github.docs_organization_id');

        // env() turns "true" into a boolean, which would otherwise read as 1.
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    public static function owns(Project $project): bool
    {
        $id = self::id();

        return $id !== null && $project->organization_id === $id;
    }
}
