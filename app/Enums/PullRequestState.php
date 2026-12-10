<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a ticket's pull request stands on GitHub, as the webhook last told it.
 */
enum PullRequestState: string
{
    case Open = 'open';
    case Draft = 'draft';
    case Merged = 'merged';
    case Closed = 'closed';
}
