<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use RuntimeException;

/**
 * GitHub gave no answer the build status can use: the token is not set
 * (unconfigured), may not read the list (forbidden, or missing: GitHub
 * answers 404 for some lists a token lacks the permission for), or GitHub
 * failed (error). $status is GitHub's HTTP status, when it answered.
 */
final class BuildStatusReadFailed extends RuntimeException
{
    public function __construct(public readonly string $problem, public readonly ?int $status)
    {
        parent::__construct($problem);
    }

    /** Whether the token lacks a permission, rather than GitHub failing. */
    public function isPermission(): bool
    {
        return in_array($this->problem, ['forbidden', 'missing'], true);
    }
}
