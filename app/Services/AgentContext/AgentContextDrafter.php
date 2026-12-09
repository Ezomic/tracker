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
     * starting the run to check and edit, empty when there is nothing to add;
     * and the readiness checklist rated as if the notes were part of the ticket.
     *
     * @return array{context: string, criteria: array<string, string>}
     *
     * @throws AgentContextDraftFailed
     */
    public function draft(string $ticket, ClaudeUsageTag $tag): array;
}
