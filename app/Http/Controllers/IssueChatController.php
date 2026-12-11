<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SendChatMessageAction;
use App\Http\Requests\SendChatMessageRequest;
use App\Models\Issue;
use App\Models\IssueChatMessage;
use App\Services\Chat\TicketChatFailed;
use App\Services\Integrations;
use App\Support\AgentRuns;
use App\Support\ChatBudget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class IssueChatController extends Controller
{
    /**
     * A message to Claude in the ticket's chat. Anyone who may edit the
     * ticket may ask, since the reply can change it.
     */
    public function store(SendChatMessageRequest $request, Issue $issue, SendChatMessageAction $action, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $issue);
        abort_unless($integrations->claude($issue->project) && ! $issue->isEpic(), 403);

        if (! ChatBudget::take($issue->project)) {
            return back()->withErrors(['chat' => __('This project used its :count chat messages to Claude for today. The chat opens again tomorrow.', ['count' => ChatBudget::DAILY_LIMIT])]);
        }

        try {
            $action->handle($issue, $this->currentUser($request), $request->message());
        } catch (TicketChatFailed) {
            return back()->withErrors(['chat' => __('Claude could not answer. Try again in a moment.')]);
        }

        return back();
    }

    /**
     * Put the ticket back as it was before a reply of Claude's changed it.
     */
    public function undo(Request $request, Issue $issue, IssueChatMessage $message, SendChatMessageAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);
        abort_unless($message->issue_id === $issue->id && $message->change !== null && $message->undone_at === null, 404);

        if (AgentRuns::active($issue) !== null) {
            return back()->withErrors(['chat' => AgentRuns::busyMessage()]);
        }

        if (! $action->undo($message, $this->currentUser($request))) {
            return back()->withErrors(['chat' => __('The ticket changed since, so nothing was put back. Use the description history to restore an older version.')]);
        }

        return back();
    }
}
