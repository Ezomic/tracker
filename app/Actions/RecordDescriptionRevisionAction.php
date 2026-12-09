<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\User;

class RecordDescriptionRevisionAction
{
    /**
     * Autosave writes the description every few keystrokes. Edits by the same
     * person this close together count as one change, so the version kept is
     * the one from before they started typing.
     */
    public const int MERGE_SECONDS = 300;

    /**
     * Keep the description as it was before a change. A reason (before
     * Claude's rewrite, before a restore) always gets its own version.
     */
    public function handle(Issue $issue, ?string $previous, ?User $user, ?string $reason = null): void
    {
        $latest = $issue->descriptionRevisions()->latest('id')->first();

        if ($reason === null && $user !== null && $latest !== null
            && $latest->user_id === $user->id
            && $latest->created_at->gt(now()->subSeconds(self::MERGE_SECONDS))) {
            return;
        }

        if ($latest !== null && $latest->description === $previous && $latest->created_at->gt(now()->subSeconds(self::MERGE_SECONDS))) {
            return;
        }

        $issue->descriptionRevisions()->create([
            'user_id' => $user?->id,
            'description' => $previous,
            'reason' => $reason,
        ]);
    }
}
