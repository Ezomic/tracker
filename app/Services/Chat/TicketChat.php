<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeTicketChat::class)]
interface TicketChat
{
    /**
     * Claude's reply to a message in a ticket's chat, and the ticket's new
     * description and technical part when the reply changes them (null when
     * it leaves one as it is).
     *
     * @param  string  $context  the ticket, its last check and the chat so far
     * @return array{reply: string, description: string|null, technical: string|null}
     *
     * @throws TicketChatFailed
     */
    public function reply(string $context, string $message, bool $mayEdit, ClaudeUsageTag $tag): array;
}
