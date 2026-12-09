<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Support\ClaudeUsageTag;
use App\Support\ReadinessCriteria;

final class FakeAgentContextDrafter implements AgentContextDrafter
{
    /** @var list<string> */
    public array $tickets = [];

    /**
     * @param  array<string, string>  $criteria
     */
    public function __construct(private readonly string|AgentContextDraftFailed $result = '', private readonly array $criteria = []) {}

    public function draft(string $ticket, ClaudeUsageTag $tag): array
    {
        $this->tickets[] = $ticket;

        if ($this->result instanceof AgentContextDraftFailed) {
            throw $this->result;
        }

        return ['context' => $this->result, 'criteria' => ReadinessCriteria::from($this->criteria)];
    }
}
