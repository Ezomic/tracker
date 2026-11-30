<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Issue;
use App\Models\Project;

final class GithubIssueLookup
{
    /**
     * The issue a GitHub event names, but only when the event comes from a
     * repository linked to a project in that issue's organization. The webhook
     * secret is shared by the whole instance, so without this any repository
     * carrying the webhook (or a fork of one) could move any tenant's issues.
     * Sibling projects count because deploy PRs land from the infra repo.
     */
    public static function find(?string $identifier, mixed $repository): ?Issue
    {
        if ($identifier === null || ! is_string($repository) || $repository === '') {
            return null;
        }

        $issue = Issue::query()->with('project')->where('identifier', $identifier)->first();

        if ($issue === null) {
            return null;
        }

        $organizationId = $issue->project->organization_id;
        $projects = $organizationId === null
            ? collect([$issue->project])
            : Project::query()->where('organization_id', $organizationId)->get(['id', 'github_repos']);

        $wanted = strtolower($repository);

        return $projects->contains(fn (Project $project): bool => in_array($wanted, $project->githubRepoSlugs(), true))
            ? $issue
            : null;
    }
}
