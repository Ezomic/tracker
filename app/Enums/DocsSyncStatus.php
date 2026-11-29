<?php

declare(strict_types=1);

namespace App\Enums;

enum DocsSyncStatus: string
{
    case Succeeded = 'succeeded';
    /** The notes match the repository, except for what the run reports as left out. */
    case Partial = 'partial';
    case Failed = 'failed';
}
