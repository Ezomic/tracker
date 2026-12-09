<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\User;
use App\Models\WorkflowState;
use App\Services\GitHub\AgentRunFailed;
use App\Services\GitHub\GitHubActionsClient;
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class StartAgentRunAction
{
    /** One run per ticket in this window, so a double click starts one. */
    public const int LOCK_SECONDS = 600;

    /** Workflow inputs have no documented size limit; stay well inside the request's. */
    private const int TICKET_MAX = 50000;

    public function __construct(
        private readonly GitHubActionsClient $github,
        private readonly MoveIssueToStateAction $move = new MoveIssueToStateAction,
        private readonly ResolveWorkflowStateAction $resolve = new ResolveWorkflowStateAction,
    ) {}

    /**
     * Start Claude on the ticket in the project's repository. It works on the
     * ticket's branch and opens a draft pull request, which the pull request
     * webhook then links back here.
     *
     * @throws AgentRunFailed
     */
    public function handle(Issue $issue, User $user, string $repository): string
    {
        if (! Cache::add($this->lockKey($issue), true, self::LOCK_SECONDS)) {
            throw new AgentRunFailed('busy');
        }

        try {
            $url = $this->github->dispatch($repository, [
                'identifier' => $issue->identifier,
                'branch' => $issue->branch_name,
                'ticket' => mb_substr($this->ticket($issue), 0, self::TICKET_MAX),
            ]);
        } catch (AgentRunFailed $failed) {
            Cache::forget($this->lockKey($issue));

            throw $failed;
        }

        if ($issue->status === IssueStatus::Backlog) {
            $this->startWork($issue);
        }

        $issue->recordActivity('agent_started', ['url' => $url], $user->id);

        return $url;
    }

    /**
     * The ticket, plus the readiness check's open questions with the answer it
     * suggested, so the agent can start on a ticket that is not fully settled
     * and say in its pull request which answers it assumed.
     */
    private function ticket(Issue $issue): string
    {
        $text = TicketText::for($issue);
        $questions = $issue->readiness['questions'] ?? [];

        if ($questions === []) {
            return $text;
        }

        $lines = [];

        foreach ($questions as $index => $question) {
            $suggestion = $issue->readiness['suggestions'][$index] ?? '';
            $lines[] = "- **{$question}** ".($suggestion !== '' ? $suggestion : '(no assumption: ask this in the pull request)');
        }

        return $text."\n\n## Assumed answers to open questions\n\n".implode("\n", $lines);
    }

    /**
     * Through the lane when the project has one, so the board column and the
     * status move together, as the pull request webhook does.
     */
    private function startWork(Issue $issue): void
    {
        $state = $this->resolve->handle($issue->project, IssueStatus::InProgress);

        if ($state instanceof WorkflowState) {
            $this->move->handle($issue, $state);

            return;
        }

        $issue->forceFill(['status' => IssueStatus::InProgress])->save();
    }

    private function lockKey(Issue $issue): string
    {
        return "agent-run:{$issue->id}";
    }
}
