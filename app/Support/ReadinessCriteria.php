<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The fixed checklist a readiness check rates, and what the tracker derives
 * from it. Claude only rates each point; the percentage, "ready" and "can
 * start" are computed here, so they move only when a rating moves.
 */
final class ReadinessCriteria
{
    public const array KEYS = ['goal', 'result', 'acceptance', 'roles', 'data', 'errors', 'consistency', 'buildable'];

    public const array RATINGS = ['met', 'partial', 'missing', 'n/a'];

    /**
     * Claude's ratings kept to the checklist; anything unrated counts as missing.
     *
     * @return array<string, string>
     */
    public static function from(mixed $ratings): array
    {
        $ratings = is_array($ratings) ? $ratings : [];
        $kept = [];

        foreach (self::KEYS as $key) {
            $rating = $ratings[$key] ?? null;
            $kept[$key] = in_array($rating, self::RATINGS, true) ? $rating : 'missing';
        }

        return $kept;
    }

    /**
     * Met counts fully, partial half; points that do not apply are left out.
     *
     * @param  array<string, string>  $criteria
     */
    public static function score(array $criteria): int
    {
        $applicable = array_filter($criteria, fn (string $rating): bool => $rating !== 'n/a');

        if ($applicable === []) {
            return 100;
        }

        $points = array_sum(array_map(fn (string $rating): float => match ($rating) {
            'met' => 1.0,
            'partial' => 0.5,
            default => 0.0,
        }, $applicable));

        return (int) round($points / count($applicable) * 100);
    }

    /**
     * @param  array<string, string>  $criteria
     */
    public static function ready(array $criteria): bool
    {
        return array_diff($criteria, ['met', 'n/a']) === [];
    }

    /**
     * Points a builder may decide alone when the ticket is silent, stating the
     * choice in the pull request: how errors are handled. Roles, fields,
     * contradictions and work that cannot be built yet (too big, or resting on
     * what does not exist) are the writer's call, so they still block.
     */
    private const array BUILDER_DECIDES = ['errors'];

    /**
     * Enough to begin: the goal is clear, the result at least partly, and
     * nothing the writer must decide is wholly missing. What is left are
     * choices a builder can make and state.
     *
     * @param  array<string, string>  $criteria
     */
    public static function canStart(array $criteria): bool
    {
        if (self::ready($criteria)) {
            return true;
        }

        $blocking = array_diff_key($criteria, array_flip(self::BUILDER_DECIDES));

        return $criteria['goal'] === 'met'
            && in_array($criteria['result'], ['met', 'partial'], true)
            && ! in_array('missing', $blocking, true);
    }
}
