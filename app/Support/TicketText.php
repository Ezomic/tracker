<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Comment;
use App\Models\Issue;

/**
 * A ticket written out as Markdown for Claude: title, description, parent epic
 * and the comment thread.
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
                ->map(fn (Comment $comment): string => '**'.($comment->user->name ?? 'A former member')."** ({$comment->created_at->toDateString()}):\n{$comment->body}")
                ->implode("\n\n");
        }

        return implode("\n\n", $parts);
    }
}
