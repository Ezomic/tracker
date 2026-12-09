<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ClaudeUsageTag;
use App\Support\TicketImages;
use App\Support\TicketText;

class CheckIssueReadinessAction
{
    private const int MAX_ITEMS = 10;

    public function __construct(private readonly ReadinessChecker $checker) {}

    /**
     * Ask Claude whether the ticket is ready to build, and keep the answer on
     * the issue with a fingerprint of what it read, so the page can tell when
     * the ticket changed since. Without a user it is an automatic check, which
     * stays off the timeline so edits do not fill it with checks.
     *
     * @throws ReadinessCheckFailed
     */
    public function handle(Issue $issue, ?User $user): void
    {
        $verdict = $this->checker->check(TicketText::for($issue), ClaudeUsageTag::for(ClaudeUsageTag::READINESS, $issue->project), TicketImages::for($issue));

        if (! is_bool($verdict['ready'] ?? null)) {
            throw new ReadinessCheckFailed('unreadable');
        }

        [$questions, $suggestions] = $this->questions($verdict['questions'] ?? null, $verdict['suggestions'] ?? null);

        $issue->forceFill(['readiness' => [
            'ready' => $verdict['ready'],
            'score' => $this->score($verdict['ready'], $verdict['score'] ?? null),
            'summary' => is_string($verdict['summary'] ?? null) ? trim($verdict['summary']) : '',
            'missing' => $this->strings($verdict['missing'] ?? null),
            'questions' => $questions,
            'suggestions' => $suggestions,
            'fingerprint' => $issue->readinessFingerprint(),
            'checked_at' => now()->toIso8601String(),
            'checked_by' => $user?->id,
            'posted' => false,
        ]])->save();

        if ($user !== null) {
            $issue->recordActivity('readiness_checked', ['ready' => $verdict['ready']], $user->id);
        }
    }

    /**
     * A ready ticket is 100; one that is not stays below it, whatever Claude
     * said, so the percentage and the verdict never disagree.
     */
    private function score(bool $ready, mixed $score): ?int
    {
        if ($ready) {
            return 100;
        }

        return is_int($score) ? max(0, min(99, $score)) : null;
    }

    /**
     * The questions with the suggested answer at the same position: dropping an
     * empty question drops its suggestion with it, so the two stay paired.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function questions(mixed $questions, mixed $suggestions): array
    {
        $questions = is_array($questions) ? array_values($questions) : [];
        $suggestions = is_array($suggestions) ? array_values($suggestions) : [];
        $kept = [[], []];

        foreach ($questions as $index => $question) {
            $question = is_string($question) ? trim($question) : '';

            if ($question === '' || count($kept[0]) === self::MAX_ITEMS) {
                continue;
            }

            $suggestion = $suggestions[$index] ?? '';
            $kept[0][] = $question;
            $kept[1][] = is_string($suggestion) ? trim($suggestion) : '';
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $kept = array_filter(array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', $items), fn (string $item): bool => $item !== '');

        return array_slice(array_values($kept), 0, self::MAX_ITEMS);
    }
}
