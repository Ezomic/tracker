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
    public const array KEYS = ['goal', 'result', 'acceptance', 'roles', 'data', 'errors', 'consistency'];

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
     * Enough to begin: the goal and the result are clear and nothing is wholly
     * missing, so what is left are choices a builder can make and state.
     *
     * @param  array<string, string>  $criteria
     */
    public static function canStart(array $criteria): bool
    {
        if (self::ready($criteria)) {
            return true;
        }

        return $criteria['goal'] === 'met'
            && $criteria['result'] === 'met'
            && ! in_array('missing', $criteria, true);
    }
}
