<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\Chat\TicketChat;
use App\Services\Chat\TicketChatFailed;
use App\Support\ClaudeUsageTag;

final class FakeTicketChat implements TicketChat
{
    /** @var list<array{context: string, message: string, mayEdit: bool}> */
    public array $calls = [];

    /**
     * @param  array{reply: string, description: string|null, technical: string|null}|TicketChatFailed  $result
     */
    public function __construct(private readonly array|TicketChatFailed $result) {}

    public function reply(string $context, string $message, bool $mayEdit, ClaudeUsageTag $tag): array
    {
        $this->calls[] = ['context' => $context, 'message' => $message, 'mayEdit' => $mayEdit];

        if ($this->result instanceof TicketChatFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
