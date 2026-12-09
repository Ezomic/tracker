<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ClaudeUsageTag;

final class FakeReadinessChecker implements ReadinessChecker
{
    /** @var list<string> */
    public array $tickets = [];

    /**
     * @param  array<string, mixed>|ReadinessCheckFailed  $result
     */
    public function __construct(private readonly array|ReadinessCheckFailed $result = []) {}

    public function check(string $ticket, ClaudeUsageTag $tag): array
    {
        $this->tickets[] = $ticket;

        if ($this->result instanceof ReadinessCheckFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
