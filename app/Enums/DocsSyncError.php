<?php

declare(strict_types=1);

namespace App\Enums;

enum DocsSyncError: string
{
    case TokenRejected = 'token_rejected';
    case OrganizationNotTrusted = 'organization_not_trusted';
    case RepositoryNotLinked = 'repository_not_linked';
    case RepositoryNotFound = 'repository_not_found';
    case RepositoryMoved = 'repository_moved';
    case RepositoryEmpty = 'repository_empty';
    case Forbidden = 'forbidden';
    case RateLimited = 'rate_limited';
    case Unreachable = 'unreachable';
    case GitHubError = 'github_error';
    case UnexpectedResponse = 'unexpected_response';
    case TreeTruncated = 'tree_truncated';
    case TooMuch = 'too_much';
    case FolderMissing = 'folder_missing';
    case Unexpected = 'unexpected';

    /**
     * Whether the cause is GitHub, the token or the server, which the scheduled
     * run reports by failing. The rest a project admin fixes, and sees on the
     * settings page.
     */
    public function isInfrastructure(): bool
    {
        return match ($this) {
            self::TokenRejected,
            self::Forbidden,
            self::RateLimited,
            self::Unreachable,
            self::GitHubError,
            self::UnexpectedResponse,
            self::Unexpected => true,
            self::OrganizationNotTrusted,
            self::RepositoryNotLinked,
            self::RepositoryNotFound,
            self::RepositoryMoved,
            self::RepositoryEmpty,
            self::TreeTruncated,
            self::TooMuch,
            self::FolderMissing => false,
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TokenRejected => 'GitHub rejected the token.',
            self::OrganizationNotTrusted => 'The organization of this project may not use docs sync. Its synced notes were archived.',
            self::RepositoryNotLinked => 'The repository is no longer linked to the project.',
            self::RepositoryNotFound => 'The repository does not exist, or the token cannot read it.',
            self::RepositoryMoved => 'The repository was renamed or moved. Update the project link.',
            self::RepositoryEmpty => 'The repository has no commits.',
            self::Forbidden => 'The token is not allowed to read this repository.',
            self::RateLimited => 'GitHub rate limit reached. The next run will try again.',
            self::Unreachable => 'GitHub could not be reached.',
            self::GitHubError => 'GitHub returned an error.',
            self::UnexpectedResponse => 'GitHub sent an answer that could not be read.',
            self::TreeTruncated => 'The folder is too large for GitHub to list.',
            self::TooMuch => 'There are more than 500 markdown files or 20 MB to read at once.',
            self::FolderMissing => 'The folder does not exist on the default branch.',
            self::Unexpected => 'The sync stopped on an unexpected error.',
        };
    }
}
