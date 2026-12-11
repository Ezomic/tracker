<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;
use Illuminate\Support\Facades\Cache;

/**
 * How many chat messages to Claude a project may send per day. Each one is a
 * paid call, so a runaway day stops the chat until tomorrow.
 */
final class ChatBudget
{
    public const int DAILY_LIMIT = 200;

    /**
     * Use one message from today's budget, or false when it is spent.
     */
    public static function take(Project $project): bool
    {
        $key = "chat-budget:{$project->id}:".now()->toDateString();
        Cache::add($key, 0, now()->endOfDay());

        return Cache::increment($key) <= self::DAILY_LIMIT;
    }
}
