<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Support\ClaudeUsageTag;

final class FakeAgentContextDrafter implements AgentContextDrafter
{
    /** @var list<string> */
    public array $tickets = [];

    public function __construct(private readonly string|AgentContextDraftFailed $result = '') {}

    public function draft(string $ticket, ClaudeUsageTag $tag): string
    {
        $this->tickets[] = $ticket;

        if ($this->result instanceof AgentContextDraftFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
