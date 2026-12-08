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
                'ticket' => mb_substr(TicketText::for($issue), 0, self::TICKET_MAX),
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
