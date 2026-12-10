<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\StartAgentRunAction;
use App\Models\Issue;
use App\Models\User;
use App\Services\GitHub\AgentRunFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts Claude on the next part of a split ticket, once the run of the part
 * before has ended, on a branch made from that part's branch. Off the webhook
 * request: starting a run calls GitHub twice. When it cannot start, the ticket
 * says so and stays where it is; the parts built so far are still open.
 */
class StartNextPartJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Issue $issue,
        public string $repository,
        public string $branch,
        public string $base,
        public int $part,
    ) {}

    public function handle(StartAgentRunAction $start): void
    {
        $issue = $this->issue;
        // The parts go on in the name of whoever started the first one.
        $starter = $issue->activities()->where('type', 'agent_started')->orderByDesc('id')->first()?->user;

        try {
            if (! $starter instanceof User) {
                throw new AgentRunFailed('error');
            }

            $start->handle($issue, $starter, $this->repository, branch: $this->branch, base: $this->base);
        } catch (AgentRunFailed $failed) {
            $issue->recordActivity('agent_next_failed', [
                'repository' => strtolower($this->repository),
                'part' => $this->part,
                'reason' => $failed->getMessage(),
            ]);
        }
    }
}
