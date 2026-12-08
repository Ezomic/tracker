<?php

declare(strict_types=1);

namespace App\Services\Planning;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeTicketPlanner::class)]
interface TicketPlanner
{
    /**
     * Propose tickets for the points in a note. The context lists the
     * project's epics and open tickets. The fields come back as written, so
     * they still need checking.
     *
     * @return list<mixed>
     *
     * @throws TicketPlanFailed
     */
    public function plan(string $note, string $context, ClaudeUsageTag $tag): array;
}
