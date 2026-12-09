<?php

declare(strict_types=1);

namespace App\Services\Improving;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeTicketImprover::class)]
interface TicketImprover
{
    /**
     * Rewrite a ticket's description so it is ready to build. The text comes
     * back as written, so it still needs checking.
     *
     * @throws TicketImproveFailed
     */
    public function improve(string $ticket, ClaudeUsageTag $tag): string;
}
