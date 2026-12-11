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

        if (($issue->technical ?? '') !== '') {
            $parts[] = "## Technical\n\n{$issue->technical}";
        }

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
     * A description without the "# PB-1 Title" heading Claude is shown above
     * it. Claude sometimes hands it back as part of the description, and each
     * rewrite then stacked one more copy on top, so every copy at the start
     * goes, at any heading level, also when spaced or cased differently.
     */
    public static function withoutTitleHeading(Issue $issue, string $description): string
    {
        $heading = '/\A\s*#{1,6}[ \t]*'.preg_quote($issue->identifier, '/').'[ \t]+'
            .implode('\s+', array_map(fn (string $word): string => preg_quote($word, '/'), preg_split('/\s+/', trim($issue->title)) ?: []))
            .'[ \t]*(\R|\z)/iu';

        do {
            $description = (string) preg_replace($heading, '', $description, 1, $count);
        } while ($count > 0);

        return trim($description);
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
