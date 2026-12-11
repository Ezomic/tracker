<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\User;
use App\Services\Readiness\ClaudeReadinessChecker;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\Cast;
use App\Support\ClaudeUsageTag;
use App\Support\OtherTicketDecisions;
use App\Support\ReadinessCriteria;
use App\Support\RelatedTickets;
use App\Support\TicketImages;
use App\Support\TicketText;

class CheckIssueReadinessAction
{
    private const int MAX_ITEMS = 10;

    public function __construct(
        private readonly ReadinessChecker $checker,
        private readonly LinkIssuesAction $link = new LinkIssuesAction,
    ) {}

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
        $gaps = $this->gaps($verdict['gaps'] ?? null, $issue);
        $asked = array_values(array_filter($gaps, fn (array $gap): bool => $gap['question'] !== ''));
        $dependsOn = $this->dependsOn(array_column($gaps, 'waits_on'), $issue);
        $waiting = $this->open($dependsOn, $issue);
        $previous = $issue->readiness['depends_on'] ?? [];

        $plan = $this->repositories($verdict['repositories'] ?? null, $issue);

        $issue->forceFill(['readiness' => [
            'ready' => $ready && $waiting === [],
            // A ticket that waits on another one that is not built yet cannot start, however clear it is.
            'can_start' => ReadinessCriteria::canStart($criteria) && $waiting === [],
            'score' => ReadinessCriteria::score($criteria),
            'criteria' => $criteria,
            'summary' => is_string($verdict['summary'] ?? null) ? trim($verdict['summary']) : '',
            'gaps' => $gaps,
            // The same gaps in the lists the rest of the tracker reads (the agent's assumed
            // answers, the posted questions, Improve), and older pages show.
            'missing' => array_column($gaps, 'problem'),
            'questions' => array_column($asked, 'question'),
            'suggestions' => array_column($asked, 'suggestion'),
            'question_kinds' => array_column($asked, 'kind'),
            'question_repositories' => array_column($asked, 'repository'),
            'advice' => $this->advice($gaps, $criteria),
            'repositories' => $plan,
            'repository_needs' => $this->repositoryNeeds($verdict['repositories'] ?? null, $verdict['repository_needs'] ?? null, $plan, $issue),
            'depends_on' => $dependsOn,
            'fingerprint' => $issue->readinessFingerprint(),
            'related' => RelatedTickets::fingerprint($issue),
            'checked_at' => now()->toIso8601String(),
            'checked_by' => $user?->id,
            'posted' => false,
        ]])->save();

        if ($user !== null) {
            $issue->recordActivity('readiness_checked', ['ready' => $ready], $user->id);
        }

        $this->linkBlockers($issue, array_diff($waiting, $previous));
    }

    /**
     * A ticket the check says this one waits on, and that is not built yet, is
     * linked as its blocker, so the board shows it blocked and Claude is not
     * started on it. Only when a check names it for the first time: a link a
     * person removed stays removed while the checks keep naming it.
     *
     * @param  array<string>  $identifiers
     */
    private function linkBlockers(Issue $issue, array $identifiers): void
    {
        foreach (Issue::query()->where('project_id', $issue->project_id)->whereIn('identifier', $identifiers)->get() as $blocker) {
            $this->link->handle($issue, $blocker, IssueRelation::BlockedBy);
        }
    }

    /**
     * Of the tickets named, the ones that are not done.
     *
     * @param  list<string>  $identifiers
     * @return list<string>
     */
    private function open(array $identifiers, Issue $issue): array
    {
        $open = Issue::query()
            ->where('project_id', $issue->project_id)
            ->whereIn('identifier', $identifiers)
            ->where('status', '!=', IssueStatus::Done)
            ->pluck('identifier')
            ->map(fn (mixed $identifier): string => Cast::string($identifier))
            ->all();
        sort($open);

        return $open;
    }

    /**
     * Claude's gaps kept to what the page can show: a known checklist point and
     * a problem, the rest as "" when it is not a string. A kind or repository
     * the check made up is kept as "", like a waits_on that is not a ticket
     * identifier.
     *
     * @return list<array{criterion: string, problem: string, question: string, suggestion: string, kind: string, repository: string, waits_on: string}>
     */
    private function gaps(mixed $gaps, Issue $issue): array
    {
        $known = $this->knownRepositories($issue);
        $text = fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $kept = [];

        foreach (is_array($gaps) ? $gaps : [] as $gap) {
            $gap = is_array($gap) ? $gap : [];
            $criterion = $gap['criterion'] ?? null;
            $problem = $text($gap['problem'] ?? null);

            if (! in_array($criterion, ReadinessCriteria::KEYS, true) || $problem === '' || count($kept) === self::MAX_ITEMS) {
                continue;
            }

            $kind = $gap['kind'] ?? '';
            $waitsOn = strtoupper($text($gap['waits_on'] ?? null));

            $kept[] = [
                'criterion' => $criterion,
                'problem' => $problem,
                'question' => $text($gap['question'] ?? null),
                'suggestion' => $text($gap['suggestion'] ?? null),
                'kind' => in_array($kind, ClaudeReadinessChecker::QUESTION_KINDS, true) ? $kind : '',
                'repository' => $known[strtolower($text($gap['repository'] ?? null))] ?? '',
                'waits_on' => preg_match('/^[A-Z][A-Z0-9]*-\d+$/', $waitsOn) === 1 ? $waitsOn : '',
            ];
        }

        return $kept;
    }

    /**
     * Per checklist point that is not met, the first text to add from a gap
     * without a question, as the page offered advice before gaps.
     *
     * @param  list<array{criterion: string, problem: string, question: string, suggestion: string, kind: string, repository: string, waits_on: string}>  $gaps
     * @param  array<string, string>  $criteria
     * @return array<string, string>
     */
    private function advice(array $gaps, array $criteria): array
    {
        $advice = [];

        foreach ($gaps as $gap) {
            if ($gap['question'] === '' && $gap['suggestion'] !== '' && ! isset($advice[$gap['criterion']])) {
                $advice[$gap['criterion']] = $gap['suggestion'];
            }
        }

        return ReadinessCriteria::advice($advice, $criteria);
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
}
