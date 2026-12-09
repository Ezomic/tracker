<?php

declare(strict_types=1);

namespace App\Services\Readiness;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudeReadinessChecker::class)]
interface ReadinessChecker
{
    /**
     * Judge whether a ticket holds enough to start building it. The fields
     * come back as written, so they still need checking.
     *
     * @return array<mixed>
     *
     * @throws ReadinessCheckFailed
     */
    public function check(string $ticket, ClaudeUsageTag $tag): array;
}
