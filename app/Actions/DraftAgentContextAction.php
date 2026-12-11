<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StartAgentRunRequest;
use App\Models\Issue;
use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Services\AgentContext\ClaudeAgentContextDrafter;
use App\Support\ClaudeUsageTag;
use App\Support\OtherTicketDecisions;
use App\Support\ReadinessCriteria;
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class DraftAgentContextAction
{
    /** Long enough to reopen the dialog for free, short enough not to pile up. */
    private const int CACHE_SECONDS = 86400;

    public function __construct(private readonly AgentContextDrafter $drafter) {}

    /**
     * Proposed extra context for a run in the repository, with the ticket's
     * readiness score now and as the draft would make it. Nothing is saved on
     * the ticket: the person edits it and it only lands there when the run
     * starts. One draft per version of the ticket, its check and the
     * repository, so reopening the dialog costs nothing; a failure is not kept.
     *
     * @return array{context: string, score_before: int|null, score_after: int|null}
     *
     * @throws AgentContextDraftFailed
     */
    public function handle(Issue $issue, string $repository): array
    {
        $blocks = OtherTicketDecisions::blocks($issue);
        $decisions = OtherTicketDecisions::render($blocks);
        // Keyed on what is picked, not the order: editing another ticket reorders by recency.
        $keyed = $blocks;
        ksort($keyed);
        $key = sha1(json_encode([
            $issue->id,
            $issue->readinessFingerprint(),
            $issue->readiness['checked_at'] ?? null,
            // The ticket text carries the parent epic, which the fingerprint leaves out.
            $issue->parent === null ? null : [$issue->parent->title, $issue->parent->description],
            // And the decisions of other tickets, which change without this one changing.
            $keyed,
            $repository,
            ClaudeAgentContextDrafter::VERSION,
        ], JSON_THROW_ON_ERROR));

        /** @var array{context: string, criteria: array<string, string>} $draft */
        $draft = Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->drafter->draft(
            $this->ticket($issue, $repository, $decisions),
            ClaudeUsageTag::for(ClaudeUsageTag::AGENT_CONTEXT, $issue->project),
        ));
        $current = $issue->readiness['criteria'] ?? null;
        $raised = $current === null ? null : $this->raised($current, $draft['criteria']);

        return [
            // Cut to what the start accepts, so a prefilled draft never fails it.
            'context' => mb_substr($draft['context'], 0, StartAgentRunRequest::CONTEXT_MAX),
            // Only against a check with ratings: a score from scratch would not compare with the ticket's.
            'score_before' => $current === null ? null : ReadinessCriteria::score($current),
            'score_after' => $raised === null ? null : ReadinessCriteria::score($raised),
        ];
    }

    /**
     * Each point the last check rated, at the better of that rating and the
     * drafted one: context only adds to a ticket, so it never lowers a point,
     * what does not apply keeps not applying, and a point that check did not
     * know (an older checklist) stays out, so both scores count the same points.
     *
     * @param  array<string, string>  $current
     * @param  array<string, string>  $drafted
     * @return array<string, string>
     */
    private function raised(array $current, array $drafted): array
    {
        $levels = ['missing', 'partial', 'met'];
        $rank = array_flip($levels);
        $raised = [];

        foreach ($current as $key => $rating) {
            $raised[$key] = in_array('n/a', [$rating, $drafted[$key]], true)
                ? $rating
                : $levels[max($rank[$rating], $rank[$drafted[$key]])];
        }

        return $raised;
    }

    private function ticket(Issue $issue, string $repository, ?string $decisions): string
    {
        $parts = [TicketText::for($issue)];

        if ($decisions !== null) {
            $parts[] = $decisions;
        }

        $readiness = $issue->readiness;

        if ($readiness !== null) {
            $found = array_map(fn (string $item): string => "- Missing: {$item}", $readiness['missing']);

            foreach ($readiness['questions'] as $index => $question) {
                $suggestion = $readiness['suggestions'][$index] ?? '';
                $found[] = "- Question: {$question}".($suggestion !== '' ? " Suggested: {$suggestion}" : '');
            }

            if ($found !== []) {
                $parts[] = "## What an earlier check found missing\n\n".implode("\n", $found);
            }
        }

        if (isset($readiness['criteria'])) {
            $ratings = array_map(fn (string $key, string $rating): string => "- {$key}: {$rating}", array_keys($readiness['criteria']), $readiness['criteria']);
            $parts[] = "## Current checklist ratings\n\n".implode("\n", $ratings);
        }

        $parts[] = "## This run\n\nThis run works in {$repository}.";

        return implode("\n\n", $parts);
    }
}
