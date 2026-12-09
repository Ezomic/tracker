<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The branch a clean dev agent run starts on: the ticket's branch with a
 * round number, -r2, -r3 and so on. A new branch starts from the default
 * branch, so the earlier round's commits stay where they were and nothing
 * is force-pushed.
 */
final class AgentBranch
{
    public static function next(string $branch): string
    {
        if (preg_match('/^(.*)-r(\d+)$/', $branch, $matches) === 1) {
            return $matches[1].'-r'.((int) $matches[2] + 1);
        }

        return "{$branch}-r2";
    }
}
