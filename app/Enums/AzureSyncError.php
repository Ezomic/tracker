<?php

declare(strict_types=1);

namespace App\Enums;

enum AzureSyncError: string
{
    case TokenRejected = 'token_rejected';
    case ProjectNotFound = 'project_not_found';
    case Forbidden = 'forbidden';
    case RateLimited = 'rate_limited';
    case Unreachable = 'unreachable';
    case AzureError = 'azure_error';
    case Changed = 'changed';
    case UnexpectedResponse = 'unexpected_response';
    case Unexpected = 'unexpected';

    /**
     * Errors that usually pass by the next run: rate limits, outages and
     * edits racing the sync. The rest need someone to change something.
     */
    public function isTransient(): bool
    {
        return match ($this) {
            self::RateLimited, self::Unreachable, self::AzureError, self::Changed => true,
            self::TokenRejected, self::ProjectNotFound, self::Forbidden, self::UnexpectedResponse, self::Unexpected => false,
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::TokenRejected => 'Azure DevOps rejected the token, or it has expired.',
            self::ProjectNotFound => 'The Azure DevOps organization or project does not exist, or the token cannot see it.',
            self::Forbidden => 'The token is not allowed to read or write work items.',
            self::RateLimited => 'Azure DevOps rate limit reached. The next run will try again.',
            self::Unreachable => 'Azure DevOps could not be reached.',
            self::AzureError => 'Azure DevOps returned an error.',
            self::Changed => 'A work item changed in Azure Boards while it was being updated. The next run will try again.',
            self::UnexpectedResponse => 'Azure DevOps sent an answer that could not be read.',
            self::Unexpected => 'The sync stopped on an unexpected error.',
        };
    }
}
