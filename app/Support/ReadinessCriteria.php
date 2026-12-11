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

    /** What each rating and point means, shared by every prompt that rates the checklist. */
    public const string CHECKLIST = <<<'TEXT'
    Each point is "met" (a developer can build it as written, small choices left to them), "partial" (named but open in a way that changes what gets built), "missing" (not there at all) or "n/a" (this ticket does not need it; a typo fix needs no roles or error cases):
    - goal: why the change is wanted.
    - result: what it should do or look like when done; for a bug, what happens and what should happen instead.
    - acceptance: how to tell it is done.
    - roles: who may do or see what.
    - data: the fields, values and validation involved.
    - errors: what happens when something fails or input is wrong.
    - consistency: the description, decisions, images and epic agree. "partial" for a conflict a builder can resolve with a sensible choice, "missing" when they contradict on what to build. Also "partial" when the ticket itself says how to cut the work into pull requests or parts and the project context's pull request rules say otherwise: name it, since the rules win. Also compare every concrete design value the ticket gives (a text size, radius or spacing in px, a colour) with the values the project context or the section Decisions in other tickets of this project fixes, such as a type or radius scale or a palette: a value off that scale or palette is a conflict, "partial" at best unless the ticket says why it departs from it; name under missing the value, the other ticket and the value it fixed.
    - buildable: it can be built now. A ticket may need changes in more than one repository: the tracker builds them in order, one pull request each, so that is never a reason to split the ticket or to lower this point. "met" when everything it builds on exists or is part of it and each repository's part is a modest change (of the size the project context names); "partial" when part of what it builds on is not settled by the project context, or when a part is clearly too big for one pull request: then name the parts under advice as steps of this same ticket, built one after the other, never as separate tickets; "missing" when it builds on something the project context says does not exist yet and that this ticket does not include, or conflicts with a decision in the project context. Check this for every acceptance criterion and decision: what it rests on that the project may not have yet (a new kind of account or user, its sign-in, a host, a new table, an internal call) counts as existing or part of this ticket only when the project context or the ticket says so, or the Related tickets section shows it done; when none does, rate "partial" at best and ask whether it exists or belongs in this ticket, and count it in the size. Name what blocks it under missing, and ask what must come first. The same holds for a statement about how existing code behaves or what uses something (which mail a flow sends, where a class or component is used): when the build depends on it and nothing you are given backs it, it is a claim to check, not a fact; rate "partial" at best, name it under missing as a claim to check, and ask it as a technical question.
    TEXT;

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
     * Claude's suggested addition per point, kept only for points that are not
     * yet met and only when it is a non-empty string: a met point needs none.
     *
     * @param  array<string, string>  $criteria
     * @return array<string, string>
     */
    public static function advice(mixed $advice, array $criteria): array
    {
        $advice = is_array($advice) ? $advice : [];
        $kept = [];

        foreach ($criteria as $key => $rating) {
            $text = $advice[$key] ?? null;
            $text = is_string($text) ? trim($text) : '';

            if ($text !== '' && in_array($rating, ['partial', 'missing'], true)) {
                $kept[$key] = $text;
            }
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
