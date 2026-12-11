<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Improving\TicketImprover;
use App\Support\ClaudeUsageTag;
use App\Support\OtherTicketDecisions;
use App\Support\TicketImages;
use App\Support\TicketText;

class ImproveIssueAction
{
    public function __construct(private readonly TicketImprover $improver) {}

    /**
     * A proposed description for the ticket. Nothing is saved: the person
     * reads it and decides whether it replaces the current one.
     *
     * @throws TicketImproveFailed
     */
    public function handle(Issue $issue): string
    {
        return TicketText::withoutTitleHeading($issue, $this->improver->improve($this->ticket($issue), ClaudeUsageTag::for(ClaudeUsageTag::IMPROVE, $issue->project), TicketImages::for($issue)));
    }

    /**
     * The ticket, plus what the last readiness check found missing, so the
     * rewrite aims at those gaps.
     */
    private function ticket(Issue $issue): string
    {
        $parts = [TicketText::for($issue)];
        $decisions = OtherTicketDecisions::section($issue);

        if ($decisions !== null) {
            $parts[] = $decisions;
        }

        $readiness = $issue->readiness;

        // Also when the ticket can start: what is still missing is what the rewrite should fix.
        if ($readiness !== null) {
            $found = array_merge(
                array_map(fn (string $item): string => "- Missing: {$item}", $readiness['missing']),
                array_map(fn (string $item): string => "- Question: {$item}", $readiness['questions']),
            );

            if ($found !== []) {
                $parts[] = "## What an earlier check found missing\n\n".implode("\n", $found);
            }
        }

        return implode("\n\n", $parts);
    }
}
