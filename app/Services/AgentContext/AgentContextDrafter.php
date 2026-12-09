<?php

declare(strict_types=1);

namespace App\Services\AgentContext;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeAgentContextDrafter::class)]
interface AgentContextDrafter
{
    /**
     * Notes for the coding agent about to build the ticket, for the person
     * starting the run to check and edit. Empty when there is nothing to add.
     *
     * @throws AgentContextDraftFailed
     */
    public function draft(string $ticket, ClaudeUsageTag $tag): string;
}
