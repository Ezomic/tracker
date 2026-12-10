<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ClaudeUsageTag;
use App\Support\ReadinessCriteria;
use App\Support\RelatedTickets;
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
        $verdict = $this->checker->check($this->ticket($issue), ClaudeUsageTag::for(ClaudeUsageTag::READINESS, $issue->project), TicketImages::for($issue));

        if (! is_array($verdict['criteria'] ?? null)) {
            throw new ReadinessCheckFailed('unreadable');
        }

        $criteria = ReadinessCriteria::from($verdict['criteria']);
        $ready = ReadinessCriteria::ready($criteria);
        [$questions, $suggestions] = $this->questions($verdict['questions'] ?? null, $verdict['suggestions'] ?? null);

        $issue->forceFill(['readiness' => [
            'ready' => $ready,
            'can_start' => ReadinessCriteria::canStart($criteria),
            'score' => ReadinessCriteria::score($criteria),
            'criteria' => $criteria,
            'summary' => is_string($verdict['summary'] ?? null) ? trim($verdict['summary']) : '',
            'missing' => $this->strings($verdict['missing'] ?? null),
            'questions' => $questions,
            'suggestions' => $suggestions,
            'advice' => ReadinessCriteria::advice($verdict['advice'] ?? null, $criteria),
            'repositories' => $this->repositories($verdict['repositories'] ?? null, $issue),
            'fingerprint' => $issue->readinessFingerprint(),
            'related' => RelatedTickets::fingerprint($issue),
            'checked_at' => now()->toIso8601String(),
            'checked_by' => $user?->id,
            'posted' => false,
        ]])->save();

        if ($user !== null) {
            $issue->recordActivity('readiness_checked', ['ready' => $ready], $user->id);
        }
    }

    /**
     * The ticket, followed by what the last check said about it, so a new check
     * revises that verdict instead of starting over.
     */
    private function ticket(Issue $issue): string
    {
        $text = TicketText::for($issue).$this->repositoryList($issue);
        $previous = $issue->readiness;

        if ($previous === null || ! isset($previous['criteria'])) {
            return $text;
        }

        $lines = ['## Previous check of this ticket'];

        foreach ($previous['criteria'] as $key => $rating) {
            $lines[] = "- {$key}: {$rating}";
        }

        foreach ($previous['missing'] as $item) {
            $lines[] = "- Missing then: {$item}";
        }

        return $text."\n\n".implode("\n", $lines);
    }

    /**
     * The repositories Claude can build this ticket in, when there is a choice,
     * so the check can say which ones it needs and in what order.
     */
    private function repositoryList(Issue $issue): string
    {
        $repositories = $issue->project->agentRepositories();

        if (count($repositories) < 2) {
            return '';
        }

        return "\n\n## Repositories\n\n".implode("\n", array_map(fn (string $repository): string => "- {$repository}", $repositories));
    }

    /**
     * The repositories the check named, only those Claude can be started in,
     * spelled as the project spells them, each once, in the check's order.
     *
     * @return list<string>
     */
    private function repositories(mixed $named, Issue $issue): array
    {
        $known = [];

        foreach ($issue->project->agentRepositories() as $repository) {
            $known[strtolower($repository)] = $repository;
        }

        $kept = [];

        foreach (is_array($named) ? $named : [] as $repository) {
            $match = is_string($repository) ? ($known[strtolower(trim($repository))] ?? null) : null;

            if ($match !== null && ! in_array($match, $kept, true)) {
                $kept[] = $match;
            }
        }

        return $kept;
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
