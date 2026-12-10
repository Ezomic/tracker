<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which part of a ticket a pull request builds, from the "Part <n> of <total>"
 * line the dev agent writes when it splits work. Null for work that was not
 * split, or a line that makes no sense.
 */
final readonly class PullRequestPart
{
    /** No ticket is split further; a higher number is a mistake, not a plan. */
    public const int MAX = 20;

    private function __construct(
        public int $number,
        public int $total,
    ) {}

    public static function from(mixed $text): ?self
    {
        if (! is_string($text) || preg_match('/^\s*(?:[-*]\s+)?Part (\d+) of (\d+)\b/mi', $text, $matches) !== 1) {
            return null;
        }

        $number = (int) $matches[1];
        $total = (int) $matches[2];

        return $number >= 1 && $number <= $total && $total <= self::MAX ? new self($number, $total) : null;
    }

    public function isLast(): bool
    {
        return $this->number === $this->total;
    }

    /** The branch of the next part: the ticket's branch with "-part<n>". */
    public function nextBranch(string $branch): string
    {
        return (preg_replace('/-part\d+$/', '', $branch) ?? $branch).'-part'.($this->number + 1);
    }
}
