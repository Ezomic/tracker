<?php

declare(strict_types=1);

namespace App\Services\AzureDevOps;

use App\Enums\AzureSyncError;
use RuntimeException;

/**
 * Carries no request or response, so the token never reaches a log.
 */
final class AzureSyncFailed extends RuntimeException
{
    public function __construct(public readonly AzureSyncError $error)
    {
        parent::__construct($error->description());
    }
}
