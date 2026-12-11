<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organization;
use App\Models\Project;
use App\Support\ClaudeKey;
use App\Support\TrustedOrganization;

/**
 * The optional third-party integrations. Each one is on only when every
 * setting it needs is filled in, so a fresh install with the env vars left
 * empty (or set to spaces) shows no controls for them and calls nobody.
 */
class Integrations
{
    /**
     * Thijssensoftware ID: single sign-on plus the portal app switcher.
     */
    public function sso(): bool
    {
        return $this->allFilled([
            'services.thijssensoftware.base_url',
            'services.thijssensoftware.client_id',
            'services.thijssensoftware.client_secret',
        ]);
    }

    /**
     * Drafting issues from pasted text with Claude: needs an API key to pay
     * for it (the organization's own, or the server's for the trusted one)
     * and the organization to have switched it on.
     */
    public function drafting(?Organization $organization): bool
    {
        return $organization !== null
            && $organization->ai_drafting_enabled
            && ClaudeKey::for($organization->id) !== null;
    }

    /**
     * Every Claude API feature in a project: drafting, readiness checks,
     * improving tickets and notes to tickets. The organization allows Claude,
     * and the project opted in on its own.
     */
    public function claude(Project $project): bool
    {
        return $project->claude_enabled && $this->drafting($project->organization);
    }

    /**
     * Starting Claude on a ticket in the project's repository: needs the agent
     * token, a chosen repository, and the project in the trusted organization,
     * since the token is shared by the whole instance.
     */
    public function agent(Project $project): bool
    {
        return $this->allFilled(['services.github.agent_token'])
            && $project->agentRepository() !== null
            && TrustedOrganization::owns($project);
    }

    /**
     * @param  list<string>  $keys
     */
    private function allFilled(array $keys): bool
    {
        foreach ($keys as $key) {
            if (blank(config($key))) {
                return false;
            }
        }

        return true;
    }
}
