<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\MoveIssueToStateAction;
use App\Actions\ResolveWorkflowStateAction;
use App\Actions\StartAgentRunAction;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\User;
use App\Models\WorkflowState;
use App\Services\GitHub\AgentRunFailed;
use App\Support\AgentPlan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts Claude in the next repository of a ticket built in several, once the
 * repositories it needs are built (or, for a ticket started before that, once
 * the pull request of the step before is merged). Off the webhook request:
 * starting a run calls GitHub more than once. When it cannot start, the ticket
 * says so, and goes back to the backlog when nothing else of it waits for
 * review or is being built, where the build button goes on in that repository; unless a run for it
 * started minutes ago (busy), which leaves the ticket as it is.
 */
class StartNextAgentRunJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Issue $issue,
        public string $repository,
    ) {}

    public function handle(StartAgentRunAction $start, MoveIssueToStateAction $move, ResolveWorkflowStateAction $resolve): void
    {
        $issue = $this->issue;
        // The run goes on in the name of whoever started the first step.
        $starter = $issue->activities()->where('type', 'agent_started')->orderByDesc('id')->first()?->user;

        try {
            if (! $starter instanceof User) {
                throw new AgentRunFailed('error');
            }

            $start->handle($issue, $starter, $this->repository, startWork: true);
        } catch (AgentRunFailed $failed) {
            // A run for this ticket started minutes ago: the step is under way.
            if ($failed->getMessage() === 'busy') {
                return;
            }

            $issue->recordActivity('agent_next_failed', ['repository' => $this->repository, 'reason' => $failed->getMessage()]);

            if (! AgentPlan::idle($issue)) {
                return;
            }

            $state = $resolve->handle($issue->project, IssueStatus::Backlog);
            $state instanceof WorkflowState
                ? $move->handle($issue, $state)
                : $issue->forceFill(['status' => IssueStatus::Backlog])->save();
        }
    }
}
