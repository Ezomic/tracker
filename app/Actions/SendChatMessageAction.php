<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\IssueChatMessage;
use App\Models\IssueDescriptionRevision;
use App\Models\User;
use App\Services\Chat\TicketChat;
use App\Services\Chat\TicketChatFailed;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\AgentRuns;
use App\Support\ClaudeUsageTag;
use App\Support\TicketText;

class SendChatMessageAction
{
    /** How much of the chat Claude reads back: the latest messages. */
    public const int HISTORY = 20;

    public function __construct(
        private readonly TicketChat $chat,
        private readonly CheckIssueReadinessAction $check,
    ) {}

    /**
     * Keep a person's message in the ticket's chat and Claude's reply to it.
     * When the reply changes the ticket, the change is saved with the text
     * from before, so it can be undone, and the ticket is checked again.
     *
     * @throws TicketChatFailed
     */
    public function handle(Issue $issue, User $user, string $message): IssueChatMessage
    {
        $context = $this->context($issue);

        $asked = $issue->chatMessages()->create(['user_id' => $user->id, 'role' => IssueChatMessage::PERSON, 'body' => $message]);

        try {
            $answer = $this->chat->reply($context, $message, AgentRuns::active($issue) === null, ClaudeUsageTag::for(ClaudeUsageTag::CHAT, $issue->project));
        } catch (TicketChatFailed $failed) {
            // The page puts the message back in the box to send again, so it is not kept twice.
            $asked->delete();

            throw $failed;
        }
        $change = [];

        foreach (IssueChatMessage::FIELDS as $field) {
            $after = $answer[$field];

            if ($after !== null && $after !== ($issue->{$field} ?? '')) {
                $change[$field] = ['before' => $issue->{$field}, 'after' => $after];
                $issue->{$field} = $after;
            }
        }

        if ($change !== []) {
            if (isset($change['description'])) {
                app(RecordDescriptionRevisionAction::class)->handle($issue, $change['description']['before'], $user, IssueDescriptionRevision::BEFORE_CHAT);
            }

            $issue->save();
            $this->checkAgain($issue);
        }

        return $issue->chatMessages()->create(['role' => IssueChatMessage::CLAUDE, 'body' => $answer['reply'], 'change' => $change === [] ? null : $change]);
    }

    /**
     * Put the ticket back as it was before a reply changed it: each part only
     * while it still reads what the reply wrote, so a later edit is never
     * lost. Returns whether anything went back.
     */
    public function undo(IssueChatMessage $reply, User $user): bool
    {
        $issue = $reply->issue;
        $restored = false;

        foreach ($reply->change ?? [] as $field => $change) {
            if (in_array($field, IssueChatMessage::FIELDS, true) && ($issue->{$field} ?? '') === $change['after']) {
                if ($field === 'description') {
                    app(RecordDescriptionRevisionAction::class)->handle($issue, $issue->description, $user, IssueDescriptionRevision::BEFORE_RESTORE);
                }

                $issue->{$field} = $change['before'];
                $restored = true;
            }
        }

        if ($restored) {
            $issue->save();
            $this->checkAgain($issue);
        }

        $reply->forceFill(['undone_at' => now()])->save();

        return $restored;
    }

    /**
     * A change from the chat is checked again right away, also in a project
     * without automatic checks: the person is waiting on the AI tab for the
     * new verdict. A failed check leaves the old one, marked as outdated.
     */
    private function checkAgain(Issue $issue): void
    {
        if ($issue->isEpic()) {
            return;
        }

        try {
            $this->check->handle($issue->fresh() ?? $issue, null);
        } catch (ReadinessCheckFailed) {
            // Logged by the checker; the page shows the check as outdated.
        }
    }

    /**
     * The ticket, what its last check found, and the latest of the chat.
     */
    private function context(Issue $issue): string
    {
        $parts = ["<ticket>\n".TicketText::for($issue)."\n</ticket>"];
        $readiness = $issue->readiness;

        if ($readiness !== null) {
            $lines = ["Summary: {$readiness['summary']}"];

            foreach ($readiness['gaps'] ?? [] as $gap) {
                $lines[] = "- {$gap['criterion']}: {$gap['problem']}".($gap['question'] === '' ? '' : " Question: {$gap['question']}").($gap['suggestion'] === '' ? '' : " Suggested: {$gap['suggestion']}");
            }

            $parts[] = "<check>\n".implode("\n", $lines)."\n</check>";
        }

        $history = $issue->chatMessages()->with('user')->latest('id')->limit(self::HISTORY)->get()->reverse();

        if ($history->isNotEmpty()) {
            $parts[] = "<chat>\n".$history->map(fn (IssueChatMessage $message): string => ($message->role === IssueChatMessage::CLAUDE ? 'Claude' : ($message->user->name ?? 'A former member')).": {$message->body}")->implode("\n\n")."\n</chat>";
        }

        return implode("\n\n", $parts);
    }
}
