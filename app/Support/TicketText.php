<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;

/**
 * A ticket written out as Markdown for Claude: title, description, parent epic,
 * the comment thread, the tickets it links to or names, and the project's
 * shared context.
 */
final class TicketText
{
    public static function for(Issue $issue): string
    {
        $parts = ["# {$issue->identifier} {$issue->title}", $issue->description ?: '(no description)'];

        if ($issue->parent !== null) {
            $parts[] = "## Parent epic: {$issue->parent->title}\n\n".($issue->parent->description ?: '(no description)');
        }

        $comments = $issue->comments()->with('user')->orderBy('created_at')->orderBy('id')->get();

        if ($comments->isNotEmpty()) {
            $parts[] = "## Comments\n\n".$comments
                ->map(fn (Comment $comment): string => '**'.($comment->user->name ?? $comment->author_name ?? 'A former member')."** ({$comment->created_at->toDateString()}):\n{$comment->body}")
                ->implode("\n\n");
        }

        $related = RelatedTickets::section($issue);

        if ($related !== null) {
            $parts[] = $related;
        }

        $context = self::projectContext($issue->project);

        if ($context !== null) {
            $parts[] = $context;
        }

        return implode("\n\n", $parts);
    }

    /**
     * The project's shared facts, as a closing section, or null when it has none.
     */
    public static function projectContext(Project $project): ?string
    {
        $context = trim($project->claude_context ?? '');

        return $context === '' ? null : "## Project context (shared facts for every ticket in this project)\n\n{$context}";
    }
}
