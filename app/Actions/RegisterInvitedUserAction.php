<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Invitation;
use App\Models\User;
use App\Services\PersonalOrganization;

class RegisterInvitedUserAction
{
    public function __construct(private readonly PersonalOrganization $organizations) {}

    /**
     * The account behind a registration: the existing one for a known address,
     * a new one for an address with an open invitation, otherwise none. The
     * address must already be lowercased, which is how invitations store it.
     */
    public function handle(string $name, string $email): ?User
    {
        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            return $existing;
        }

        if (! Invitation::query()->pending()->where('email', $email)->exists()) {
            return null;
        }

        $user = User::create(['name' => $name, 'email' => $email]);

        // Everyone needs somewhere to put their projects.
        $this->organizations->create($user);

        return $user;
    }
}
