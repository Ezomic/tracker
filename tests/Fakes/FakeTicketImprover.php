<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Anthropic\Messages\Base64ImageSource\MediaType;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Improving\TicketImprover;
use App\Support\ClaudeUsageTag;

final class FakeTicketImprover implements TicketImprover
{
    /** @var list<string> */
    public array $tickets = [];

    public function __construct(private readonly string|TicketImproveFailed $result = '') {}

    /** @var list<list<array{media_type: MediaType, data: string}>> */
    public array $images = [];

    public function improve(string $ticket, ClaudeUsageTag $tag, array $images = []): string
    {
        $this->tickets[] = $ticket;
        $this->images[] = $images;

        if ($this->result instanceof TicketImproveFailed) {
            throw $this->result;
        }

        return $this->result;
    }

    /** @var list<array{ticket: string, answers: list<array{question: string, answer: string}>}> */
    public array $folded = [];

    public function fold(string $ticket, array $answers, ClaudeUsageTag $tag): string
    {
        $this->folded[] = ['ticket' => $ticket, 'answers' => $answers];

        if ($this->result instanceof TicketImproveFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
