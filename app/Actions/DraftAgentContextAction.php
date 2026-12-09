<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Requests\StartAgentRunRequest;
use App\Models\Issue;
use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Services\AgentContext\ClaudeAgentContextDrafter;
use App\Support\ClaudeUsageTag;
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class DraftAgentContextAction
{
    /** Long enough to reopen the dialog for free, short enough not to pile up. */
    private const int CACHE_SECONDS = 86400;

    public function __construct(private readonly AgentContextDrafter $drafter) {}

    /**
     * Proposed extra context for a run in the repository. Nothing is saved on
     * the ticket: the person edits it and it only lands there when the run
     * starts. One draft per version of the ticket, its check and the
     * repository, so reopening the dialog costs nothing; a failure is not kept.
     *
     * @throws AgentContextDraftFailed
     */
    public function handle(Issue $issue, string $repository): string
    {
        $key = 'agent-context-draft:'.sha1((string) json_encode([
            $issue->id,
            $issue->readinessFingerprint(),
            $issue->readiness['checked_at'] ?? null,
            // The ticket text carries the parent epic, which the fingerprint leaves out.
            $issue->parent === null ? null : [$issue->parent->title, $issue->parent->description],
            $repository,
            ClaudeAgentContextDrafter::VERSION,
        ]));

        // Cut to what the start accepts, so a prefilled draft never fails it.
        return Cache::remember($key, self::CACHE_SECONDS, fn (): string => mb_substr($this->drafter->draft(
            $this->ticket($issue, $repository),
            ClaudeUsageTag::for(ClaudeUsageTag::AGENT_CONTEXT, $issue->project),
        ), 0, StartAgentRunRequest::CONTEXT_MAX));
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

        $parts[] = "## This run\n\nThis run works in {$repository}.";

        return implode("\n\n", $parts);
    }
}
