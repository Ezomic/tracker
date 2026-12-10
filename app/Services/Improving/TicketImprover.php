<?php

declare(strict_types=1);

namespace App\Services\Improving;

use Anthropic\Messages\Base64ImageSource\MediaType;
use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeTicketImprover::class)]
interface TicketImprover
{
    /**
     * Rewrite a ticket's description so it is ready to build. The text comes
     * back as written, so it still needs checking.
     *
     * @param  list<array{media_type: MediaType, data: string}>  $images
     *
     * @throws TicketImproveFailed
     */
    public function improve(string $ticket, ClaudeUsageTag $tag, array $images = []): string;

    /**
     * The ticket's description with accepted answers worked in: text an answer
     * replaces is changed, and the answers are kept as decisions.
     *
     * @param  list<array{question: string, answer: string}>  $answers
     *
     * @throws TicketImproveFailed
     */
    public function fold(string $ticket, array $answers, ClaudeUsageTag $tag): string;
}
