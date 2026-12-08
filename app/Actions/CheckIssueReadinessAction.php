<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;

class CheckIssueReadinessAction
{
    private const int MAX_ITEMS = 10;

    public function __construct(private readonly ReadinessChecker $checker) {}

    /**
     * Ask Claude whether the ticket is ready to build, and keep the answer on
     * the issue with a fingerprint of what it read, so the page can tell when
     * the ticket changed since. Without a user it is an automatic check, which
     * stays off the timeline so edits do not fill it with checks.
     *
     * @throws ReadinessCheckFailed
     */
    public function handle(Issue $issue, ?User $user): void
    {
        $verdict = $this->checker->check($this->ticket($issue));

        if (! is_bool($verdict['ready'] ?? null)) {
            throw new ReadinessCheckFailed('unreadable');
        }

        $issue->forceFill(['readiness' => [
            'ready' => $verdict['ready'],
            'summary' => is_string($verdict['summary'] ?? null) ? trim($verdict['summary']) : '',
            'missing' => $this->strings($verdict['missing'] ?? null),
            'questions' => $this->strings($verdict['questions'] ?? null),
            'fingerprint' => $issue->readinessFingerprint(),
            'checked_at' => now()->toIso8601String(),
            'checked_by' => $user?->id,
            'posted' => false,
        ]])->save();

        if ($user !== null) {
            $issue->recordActivity('readiness_checked', ['ready' => $verdict['ready']], $user->id);
        }
    }

    private function ticket(Issue $issue): string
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

    /**
     * @return list<string>
     */
    private function strings(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $kept = array_filter(array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', $items), fn (string $item): bool => $item !== '');

        return array_slice(array_values($kept), 0, self::MAX_ITEMS);
    }
}
