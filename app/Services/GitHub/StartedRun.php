<?php

declare(strict_types=1);

namespace App\Services\GitHub;

/**
 * A dev agent run that started. For a clean run, the pull request of the
 * earlier round it replaces and whether GitHub let the tracker close it.
 */
final readonly class StartedRun
{
    public function __construct(
        public string $url,
        public ?string $replacedPullRequest = null,
        public bool $replacedClosed = false,
    ) {}
}
