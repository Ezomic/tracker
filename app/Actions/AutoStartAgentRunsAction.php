<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\Integrations;
use App\Support\AgentRuns;
use Illuminate\Support\Facades\Log;

class AutoStartAgentRunsAction
{
    public function __construct(
        private readonly StartStartableAgentRunsAction $start,
        private readonly Integrations $integrations,
    ) {}

    /**
     * Start Claude on the project's tickets that can start, most urgent first,
     * until it builds as many at once as the project allows. The runs start
     * in the name of whoever switched this on; once they may no longer start
     * them, it switches itself off.
     *
     * @return list<string> the tickets started
     */
    public function handle(Project $project): array
    {
        $repository = $project->agentRepository();

        if (! $project->agent_auto_start || $repository === null || ! $this->integrations->agent($project)) {
            return [];
        }

        $user = $project->agent_auto_start_by === null ? null : User::query()->find($project->agent_auto_start_by);

        if ($user === null || ! $user->can('update', $project)) {
            $project->forceFill(['agent_auto_start' => false])->save();
            Log::warning("Automatic start switched off in {$project->key}: whoever switched it on may no longer start Claude there.");

            return [];
        }

        $free = $project->agent_max_running - $this->building($project);

        if ($free <= 0) {
            return [];
        }

        $result = $this->start->handle($project, $user, $repository, $free, auto: true);

        if ($result['started'] !== []) {
            Log::info("Started Claude by itself in {$project->key}.", $result);
        }

        return $result['started'];
    }

    /** The project's tickets Claude is building now. */
    private function building(Project $project): int
    {
        return $project->issues()
            ->where('status', '!=', IssueStatus::Done)
            ->whereHas('activities', fn ($query) => $query->where('type', 'agent_started')->where('created_at', '>=', now()->subHours(AgentRuns::ACTIVE_HOURS)))
            ->get()
            ->filter(fn (Issue $issue): bool => AgentRuns::active($issue) !== null)
            ->count();
    }
}
