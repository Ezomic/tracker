<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StartAgentRunRequest;
use App\Models\Issue;
use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Services\AgentContext\ClaudeAgentContextDrafter;
use App\Support\ClaudeUsageTag;
use App\Support\ReadinessCriteria;
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class DraftAgentContextAction
{
    /** Long enough to reopen the dialog for free, short enough not to pile up. */
    private const int CACHE_SECONDS = 86400;

    public function __construct(private readonly AgentContextDrafter $drafter) {}

    private const array RANK = ['missing' => 0, 'partial' => 1, 'met' => 2];

    /**
     * Proposed extra context for a run in the repository, with the ticket's
     * readiness score now and as the draft would make it. Nothing is saved on
     * the ticket: the person edits it and it only lands there when the run
     * starts. One draft per version of the ticket, its check and the
     * repository, so reopening the dialog costs nothing; a failure is not kept.
     *
     * @return array{context: string, score_before: int|null, score_after: int}
     *
     * @throws AgentContextDraftFailed
     */
    public function handle(Issue $issue, string $repository): array
    {
        $key = sha1(json_encode([
            $issue->id,
            $issue->readinessFingerprint(),
            $issue->readiness['checked_at'] ?? null,
            // The ticket text carries the parent epic, which the fingerprint leaves out.
            $issue->parent === null ? null : [$issue->parent->title, $issue->parent->description],
            $repository,
            ClaudeAgentContextDrafter::VERSION,
        ], JSON_THROW_ON_ERROR));

        /** @var array{context: string, criteria: array<string, string>} $draft */
        $draft = Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->drafter->draft(
            $this->ticket($issue, $repository),
            ClaudeUsageTag::for(ClaudeUsageTag::AGENT_CONTEXT, $issue->project),
        ));
        $current = $issue->readiness['criteria'] ?? null;

        return [
            // Cut to what the start accepts, so a prefilled draft never fails it.
            'context' => mb_substr($draft['context'], 0, StartAgentRunRequest::CONTEXT_MAX),
            'score_before' => $current === null ? null : ReadinessCriteria::score($current),
            'score_after' => ReadinessCriteria::score($current === null ? $draft['criteria'] : $this->raised($current, $draft['criteria'])),
        ];
    }

    /**
     * Each point at the better of its current and its drafted rating: context
     * only adds to a ticket, so it never lowers a point, and what does not
     * apply keeps not applying.
     *
     * @param  array<string, string>  $current
     * @param  array<string, string>  $drafted
     * @return array<string, string>
     */
    private function raised(array $current, array $drafted): array
    {
        $raised = [];

        foreach (ReadinessCriteria::from($current) as $key => $rating) {
            $draftedRating = $drafted[$key] ?? $rating;
            $raised[$key] = $rating === 'n/a' || $draftedRating === 'n/a' || self::RANK[$draftedRating] <= self::RANK[$rating]
                ? $rating
                : $draftedRating;
        }

        return $raised;
    }

    private function ticket(Issue $issue, string $repository): string
    {
        $parts = [TicketText::for($issue)];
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
