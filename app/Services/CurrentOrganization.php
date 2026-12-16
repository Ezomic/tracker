<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Resolves which organization the user is currently looking at. Held in the
 * session so it survives navigation, and on the user so a new session (once
 * the old one expired and the remember cookie signed them back in) opens in
 * the same one. Always re-checked against membership, so a stale id cannot
 * outlive being removed from an org.
 */
class CurrentOrganization
{
    private const KEY = 'current_organization_id';

    public function __construct(private readonly Session $session) {}

    public function for(User $user): ?Organization
    {
        $organization = $this->visible($user, $this->session->get(self::KEY));

        if ($organization !== null) {
            return $organization;
        }

        // A new session: the org they last picked, else (no pick yet, or it
        // is no longer theirs) any org they belong to.
        $organization = $this->visible($user, $user->last_organization_id)
            ?? Organization::query()->visibleTo($user)->orderBy('name')->first();

        if ($organization !== null) {
            $this->session->put(self::KEY, $organization->id);
        }

        return $organization;
    }

    /**
     * The current organization, required: aborts when the user belongs to none.
     */
    public function require(User $user): Organization
    {
        $organization = $this->for($user);

        abort_if($organization === null, 403);

        return $organization;
    }

    public function set(User $user, Organization $organization): void
    {
        $this->session->put(self::KEY, $organization->id);
        $user->forceFill(['last_organization_id' => $organization->id])->save();
    }

    private function visible(User $user, mixed $id): ?Organization
    {
        return is_int($id) || is_string($id)
            ? Organization::query()->visibleTo($user)->whereKey($id)->first()
            : null;
    }
}
