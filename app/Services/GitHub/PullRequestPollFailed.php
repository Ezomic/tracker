<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use RuntimeException;

/**
 * GitHub would not list a repository's pull requests: the reason is kept on
 * the poll, and the next poll tries again from the same point.
 */
class PullRequestPollFailed extends RuntimeException {}
