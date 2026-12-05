<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Organization;
use App\Models\Project;
use Illuminate\Support\Facades\Log;

/**
 * The one organization whose projects may read repositories with the shared docs
 * token. It is decided by where a project sits, never by who is asking: every
 * account owns an organization of its own. Unset or unreadable trusts nobody.
 */
final class TrustedOrganization
{
    /**
     * The configured id, but only while an organization has it. A mistyped one
     * is logged, so it gets noticed before a later organization is given it.
     */
    public static function id(): ?int
    {
        $id = self::configuredId();

        if ($id === null || Organization::query()->whereKey($id)->exists()) {
            return $id;
        }

        Log::warning("GITHUB_DOCS_ORGANIZATION_ID is {$id}, but no organization has that id. It counts as unset.");

        return null;
    }

    /** The setting as written, null when it is not a plain positive number. */
    public static function configuredId(): ?int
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
