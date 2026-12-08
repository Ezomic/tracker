<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\User;

class PostReadinessQuestionsAction
{
    public function __construct(private readonly AddCommentAction $comment) {}

    /**
     * Post the last check's questions as a comment by the user who asks, so
     * watchers are told. The comment is the check's own output, so the stored
     * fingerprint follows it and the check does not turn stale because of it.
     */
    public function handle(Issue $issue, User $user): void
    {
        $readiness = $issue->readiness;

        if ($readiness === null || $readiness['questions'] === [] || $readiness['posted']) {
            return;
        }

        $lines = array_map(fn (string $question): string => "- {$question}", $readiness['questions']);
        $this->comment->handle($issue, $user, __('Questions before this ticket can be built:')."\n\n".implode("\n", $lines));

        $issue->forceFill(['readiness' => [
            ...$readiness,
            'fingerprint' => $issue->readinessFingerprint(),
            'posted' => true,
        ]])->save();
    }
}
