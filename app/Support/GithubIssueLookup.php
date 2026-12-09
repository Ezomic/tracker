<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;

final class GithubIssueLookup
{
    /**
     * The issue a branch is named after: feature/THI-42-slug, or for a ticket
     * synced from Azure Boards the work item the dev agent names it after,
     * feature/AB15-slug.
     */
    public static function forBranch(mixed $branch, mixed $repository): ?Issue
    {
        if (! is_string($branch)) {
            return null;
        }

        if (preg_match('#^(?:feature|fix)/([A-Z]{2,10}-\d+)-#', $branch, $matches) === 1) {
            return self::find($matches[1], $repository);
        }

        if (preg_match('#^(?:feature|fix)/AB(\d+)-#', $branch, $matches) === 1) {
            return self::findAzureWorkItem($matches[1], $repository);
        }

        return null;
    }

    /**
     * Work item numbers are only unique within one Azure organization, so a
     * ticket counts only when the repository is linked in its own tracker
     * organization, exactly as for tracker identifiers.
     */
    private static function findAzureWorkItem(string $workItem, mixed $repository): ?Issue
    {
        $candidates = Issue::query()
            ->where('source', AzureSync::SOURCE)
            ->where('external_ref', $workItem)
            ->get(['id', 'identifier']);

        foreach ($candidates as $candidate) {
            $issue = self::find($candidate->identifier, $repository);

            if ($issue !== null) {
                return $issue;
            }
        }

        return null;
    }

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
