<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\User;
use App\Services\Readiness\ClaudeReadinessChecker;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ClaudeUsageTag;
use App\Support\OtherTicketDecisions;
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
        [$questions, $suggestions, $kinds, $repositories] = $this->questions($verdict, $issue);

        $plan = $this->repositories($verdict['repositories'] ?? null, $issue);

        $issue->forceFill(['readiness' => [
            'ready' => $ready,
            'can_start' => ReadinessCriteria::canStart($criteria),
            'score' => ReadinessCriteria::score($criteria),
            'criteria' => $criteria,
            'summary' => is_string($verdict['summary'] ?? null) ? trim($verdict['summary']) : '',
            'missing' => $this->strings($verdict['missing'] ?? null),
            'questions' => $questions,
            'suggestions' => $suggestions,
            'question_kinds' => $kinds,
            'question_repositories' => $repositories,
            'advice' => ReadinessCriteria::advice($verdict['advice'] ?? null, $criteria),
            'repositories' => $plan,
            'repository_needs' => $this->repositoryNeeds($verdict['repositories'] ?? null, $verdict['repository_needs'] ?? null, $plan, $issue),
            'depends_on' => $this->dependsOn($verdict['depends_on'] ?? null, $issue),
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
        $decisions = OtherTicketDecisions::section($issue);
        $text = TicketText::for($issue).($decisions === null ? '' : "\n\n{$decisions}").$this->repositoryList($issue);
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
        $known = $this->knownRepositories($issue);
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
     * For each repository of the plan, the others of the plan it needs built
     * first, paired with the check's repositories by position. A repository
     * the check dropped (unknown) drops its needs with it; a need outside the
     * plan, or on itself, is left out. Sent as an object: an empty map is {}.
     *
     * @param  list<string>  $plan
     * @return array<string, list<string>>
     */
    private function repositoryNeeds(mixed $named, mixed $needs, array $plan, Issue $issue): array
    {
        $known = $this->knownRepositories($issue);
        $needs = is_array($needs) ? array_values($needs) : [];
        $kept = [];

        foreach (is_array($named) ? array_values($named) : [] as $index => $repository) {
            $repository = is_string($repository) ? ($known[strtolower(trim($repository))] ?? null) : null;

            if ($repository === null || ! in_array($repository, $plan, true) || isset($kept[$repository])) {
                continue;
            }

            $kept[$repository] = [];

            foreach (is_array($needs[$index] ?? null) ? $needs[$index] : [] as $need) {
                $need = is_string($need) ? ($known[strtolower(trim($need))] ?? null) : null;

                if ($need !== null && $need !== $repository && in_array($need, $plan, true) && ! in_array($need, $kept[$repository], true)) {
                    $kept[$repository][] = $need;
                }
            }
        }

        return $kept;
    }

    /**
     * The tickets the check says this one waits on: only real tickets in the
     * same project, never itself, spelled as stored, each once, in the check's
     * order. They are only suggested as blockers; linking is left to a person.
     *
     * @return list<string>
     */
    private function dependsOn(mixed $named, Issue $issue): array
    {
        $wanted = [];

        foreach (is_array($named) ? $named : [] as $identifier) {
            $identifier = is_string($identifier) ? strtoupper(trim($identifier)) : '';

            if (preg_match('/^[A-Z][A-Z0-9]*-\d+$/', $identifier) === 1 && $identifier !== $issue->identifier && ! in_array($identifier, $wanted, true)) {
                $wanted[] = $identifier;
            }
        }

        $existing = Issue::query()
            ->where('project_id', $issue->project_id)
            ->whereIn('identifier', $wanted)
            ->pluck('identifier')
            ->all();

        return array_slice(array_values(array_filter($wanted, fn (string $identifier): bool => in_array($identifier, $existing, true))), 0, self::MAX_ITEMS);
    }

    /**
     * The repositories Claude can be started in, by their lowercased name.
     *
     * @return array<string, string>
     */
    private function knownRepositories(Issue $issue): array
    {
        $known = [];

        foreach ($issue->project->agentRepositories() as $repository) {
            $known[strtolower($repository)] = $repository;
        }

        return $known;
    }

    /**
     * The questions with the suggested answer, the kind (technical or domain)
     * and the repository at the same position: dropping an empty question
     * drops the rest with it, so they stay paired. A kind or repository the
     * check made up is kept as "".
     *
     * @param  array<mixed>  $verdict
     * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>}
     */
    private function questions(array $verdict, Issue $issue): array
    {
        $lists = array_map(
            fn (string $key): array => is_array($verdict[$key] ?? null) ? array_values($verdict[$key]) : [],
            ['questions', 'suggestions', 'question_kinds', 'question_repositories'],
        );
        $known = $this->knownRepositories($issue);
        $kept = [[], [], [], []];

        foreach ($lists[0] as $index => $question) {
            $question = is_string($question) ? trim($question) : '';

            if ($question === '' || count($kept[0]) === self::MAX_ITEMS) {
                continue;
            }

            $suggestion = $lists[1][$index] ?? '';
            $kind = $lists[2][$index] ?? '';
            $repository = $lists[3][$index] ?? '';
            $kept[0][] = $question;
            $kept[1][] = is_string($suggestion) ? trim($suggestion) : '';
            $kept[2][] = in_array($kind, ClaudeReadinessChecker::QUESTION_KINDS, true) ? $kind : '';
            $kept[3][] = is_string($repository) ? ($known[strtolower(trim($repository))] ?? '') : '';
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
