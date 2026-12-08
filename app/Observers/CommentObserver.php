<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\QueueReadinessCheckAction;
use App\Models\Comment;
use App\Support\IssueSearch;

/**
 * Comments are part of what a search covers and what a readiness check
 * reads, so both follow whenever the thread changes.
 */
class CommentObserver
{
    public function created(Comment $comment): void
    {
        $this->changed($comment);
    }

    public function updated(Comment $comment): void
    {
        $this->changed($comment);
    }

    public function deleted(Comment $comment): void
    {
        $this->changed($comment);
    }

    private function changed(Comment $comment): void
    {
        IssueSearch::indexFor($comment);

        if ($comment->issue !== null) {
            app(QueueReadinessCheckAction::class)->handle($comment->issue);
        }
    }
}
