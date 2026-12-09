<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\Improving\TicketImproveFailed;
use App\Services\Improving\TicketImprover;
use App\Support\ClaudeUsageTag;

final class FakeTicketImprover implements TicketImprover
{
    /** @var list<string> */
    public array $tickets = [];

    public function __construct(private readonly string|TicketImproveFailed $result = '') {}

    public function improve(string $ticket, ClaudeUsageTag $tag): string
    {
        $this->tickets[] = $ticket;

        if ($this->result instanceof TicketImproveFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
