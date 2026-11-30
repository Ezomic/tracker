<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;

/**
 * Reads the free-text repository links of a project. Only a plain github.com
 * "owner/name" comes out, so nothing else can reach an API URL.
 */
final class GitHubRepository
{
    private const string PATTERN = '#\A(?:https?://(?:www\.)?github\.com/)?([A-Za-z0-9_-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?\z#i';

    public static function slug(string $link): ?string
    {
        if (preg_match(self::PATTERN, $link, $matches) !== 1 || in_array($matches[2], ['.', '..'], true)) {
            return null;
        }

        return "{$matches[1]}/{$matches[2]}";
    }

    /**
     * @return list<string>
     */
    public static function linkedTo(Project $project): array
    {
        $slugs = [];

        foreach ($project->github_repos ?? [] as $link) {
            $slug = self::slug($link);

            if ($slug !== null) {
                $slugs[strtolower($slug)] ??= $slug;
            }
        }

        return array_values($slugs);
    }

    public static function isLinkedTo(Project $project, string $repository): bool
    {
        return in_array(strtolower($repository), array_map(strtolower(...), self::linkedTo($project)), true);
    }
}
