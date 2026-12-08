<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;
use Illuminate\Support\Facades\Cache;

/**
 * How many automatic readiness checks a project may run per day. Each one is
 * a paid call to Claude, so a busy day pauses the checks until tomorrow.
 */
final class ReadinessBudget
{
    public const int DAILY_LIMIT = 100;

    /**
     * Use one check from today's budget, or false when it is spent.
     */
    public static function take(Project $project): bool
    {
        $key = self::key($project);
        Cache::add($key, 0, now()->endOfDay());

        return Cache::increment($key) <= self::DAILY_LIMIT;
    }

    public static function spent(Project $project): bool
    {
        $used = Cache::get(self::key($project), 0);

        return is_int($used) && $used >= self::DAILY_LIMIT;
    }

    private static function key(Project $project): string
    {
        return "readiness-budget:{$project->id}:".now()->toDateString();
    }
}
