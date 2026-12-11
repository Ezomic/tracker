<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Organization;

/**
 * Which Anthropic API key pays for an organization's Claude calls: its own
 * key when it added one, else the server's key, but only for the trusted
 * organization (or for everyone on an install that trusts none, as before
 * organizations could bring a key). Any other organization brings its own.
 */
final class ClaudeKey
{
    public static function for(?int $organizationId): ?string
    {
        $organization = $organizationId === null ? null : Organization::query()->find($organizationId);
        $own = $organization?->anthropic_api_key;

        if (is_string($own) && trim($own) !== '') {
            return trim($own);
        }

        $server = config('services.anthropic.key');

        if (! is_string($server) || trim($server) === '') {
            return null;
        }

        $trusted = TrustedOrganization::id();

        return $trusted === null || $trusted === $organizationId ? trim($server) : null;
    }

    /** Whether the organization runs on the server's key rather than its own. */
    public static function usesServerKey(Organization $organization): bool
    {
        return blank($organization->anthropic_api_key) && self::for($organization->id) !== null;
    }
}
