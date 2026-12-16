<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\IssueStatus;
use App\Models\Issue;
use Illuminate\Support\Collection;

/**
 * The order of the backlog: what Claude can start first, then what still
 * needs an answer, then what waits on another ticket. Within each group the
 * readiness score, highest first and never checked last; then the board order
 * the issues came in. The board's backlog lane and auto-start both use it, so
 * the card on top is the one that starts next.
 */
final class BacklogOrder
{
    public const int STARTABLE = 0;

    public const int NOT_READY = 1;

    public const int BLOCKED = 2;

    /**
     * Whether Claude can be started on the ticket now: in the backlog, not
     * archived, not an epic, not waiting on an open ticket, and its last check
     * says it can start. Started by itself (auto), the check must also read
     * the ticket as it is now.
     *
     * Reads the loaded openBlockers, and children_count where it was counted.
     */
    public static function startable(Issue $issue, bool $auto = false): bool
    {
        return $issue->status === IssueStatus::Backlog
            && $issue->archived_at === null
            && ! self::epic($issue)
            && $issue->openBlockers->isEmpty()
            && ($issue->readiness['can_start'] ?? $issue->readiness['ready'] ?? false)
            && (! $auto || ! $issue->readinessOutdated());
    }

    public static function group(Issue $issue): int
    {
        return match (true) {
            self::startable($issue) => self::STARTABLE,
            $issue->openBlockers->isNotEmpty() => self::BLOCKED,
            default => self::NOT_READY,
        };
    }

    /**
     * Backlog issues in backlog order; every other issue keeps its place
     * among the others, so the other lanes stay as they came.
     *
     * @template TKey of array-key
     * @template TIssue of Issue
     *
     * @param  Collection<TKey, TIssue>  $issues  in board order
     * @return Collection<int, TIssue>
     */
    public static function sort(Collection $issues): Collection
    {
        $keyed = $issues->values()->map(fn (Issue $issue, int $index): array => [
            'issue' => $issue,
            'key' => $issue->status === IssueStatus::Backlog
                ? [self::group($issue), -self::score($issue), $index]
                : [0, 0, $index],
        ])->all();

        // Lanes hold one status each, so backlog and other issues are never
        // compared on the board; the index keeps each one's own order.
        usort($keyed, fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return collect(array_column($keyed, 'issue'));
    }

    /** Never checked (or checked before scores) sorts below a score of 0. */
    private static function score(Issue $issue): int
    {
        return $issue->readiness['score'] ?? -1;
    }

    private static function epic(Issue $issue): bool
    {
        $count = $issue->getAttribute('children_count');

        return $count === null ? $issue->isEpic() : Cast::int($count) > 0;
    }
}
