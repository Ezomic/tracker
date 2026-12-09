<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Anthropic\Messages\Base64ImageSource\MediaType;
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

    /** @var list<list<array{media_type: MediaType, data: string}>> */
    public array $images = [];

    public function check(string $ticket, ClaudeUsageTag $tag, array $images = []): array
    {
        $this->tickets[] = $ticket;
        $this->images[] = $images;

        if ($this->result instanceof ReadinessCheckFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
