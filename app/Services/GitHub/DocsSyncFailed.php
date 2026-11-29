<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Enums\DocsSyncError;
use RuntimeException;

/**
 * Carries only the reason: never the request, whose headers hold the token.
 */
final class DocsSyncFailed extends RuntimeException
{
    public function __construct(public readonly DocsSyncError $error)
    {
        parent::__construct($error->description());
    }
}
