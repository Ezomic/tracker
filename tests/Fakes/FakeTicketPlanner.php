<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\Planning\TicketPlanFailed;
use App\Services\Planning\TicketPlanner;
use App\Support\ClaudeUsageTag;

final class FakeTicketPlanner implements TicketPlanner
{
    /** @var list<array{note: string, context: string}> */
    public array $calls = [];

    /**
     * @param  list<mixed>|TicketPlanFailed  $result
     */
    public function __construct(private readonly array|TicketPlanFailed $result = []) {}

    public function plan(string $note, string $context, ClaudeUsageTag $tag): array
    {
        $this->calls[] = ['note' => $note, 'context' => $context];

        if ($this->result instanceof TicketPlanFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
