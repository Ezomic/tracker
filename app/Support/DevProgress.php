<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\IssueStatus;

/**
 * How far an In Progress ticket is through development, as a percentage for
 * its board card. Opening a pull request moves a ticket to In Review, so the
 * steps here are the ones before that; a ticket moved back while its pull
 * request is open shows that step.
 */
final class DevProgress
{
    public const int STARTED = 10;

    public const int COMMITTED = 40;

    public const int PULL_REQUEST = 70;

    public static function percent(IssueStatus $status, int $commits, ?string $pullRequestUrl): ?int
    {
        if ($status !== IssueStatus::InProgress) {
            return null;
        }

        if ($pullRequestUrl !== null) {
            return self::PULL_REQUEST;
        }

        return $commits > 0 ? self::COMMITTED : self::STARTED;
    }
}
