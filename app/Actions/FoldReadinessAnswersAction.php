<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Improving\TicketImprover;
use App\Support\ClaudeUsageTag;
use App\Support\TicketText;

class FoldReadinessAnswersAction
{
    public function __construct(private readonly TicketImprover $improver) {}

    /**
     * A proposed description with the accepted answers worked into the text
     * the person has in the editor, which can be ahead of the saved one. Nothing is
     * saved here: the page keeps the current text as a version and saves this
     * one, as it does for a rewrite.
     *
     * @param  list<array{question: string, answer: string}>  $answers
     *
     * @throws TicketImproveFailed
     */
    public function handle(Issue $issue, string $description, array $answers): string
    {
        // Copies an earlier fold left behind go too, so the text heals on its next fold.
        $ticket = "# {$issue->identifier} {$issue->title}\n\n".TicketText::withoutTitleHeading($issue, $description);

        return TicketText::withoutTitleHeading($issue, $this->improver->fold($ticket, $answers, ClaudeUsageTag::for(ClaudeUsageTag::IMPROVE, $issue->project)));
    }
}
