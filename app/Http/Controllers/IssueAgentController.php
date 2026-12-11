<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\StartAgentRunAction;
use App\Http\Requests\StartAgentRunRequest;
use App\Models\Issue;
use App\Services\GitHub\AgentRunFailed;
use App\Services\Integrations;
use App\Support\AgentPlan;
use App\Support\AgentRuns;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class IssueAgentController extends Controller
{
    public function store(StartAgentRunRequest $request, Issue $issue, StartAgentRunAction $action, Integrations $integrations): RedirectResponse
    {
        if (AgentRuns::active($issue) !== null) {
            return back()->withErrors(['agent' => AgentRuns::busyMessage()]);
        }

        abort_unless($integrations->agent($issue->project), 403);

        if ($issue->isEpic()) {
            return back()->withErrors(['agent' => __('Claude does not build an epic: start it on its sub-issues.')]);
        }

        // Any linked repository may be picked for this run. Without a pick Claude
        // follows the ticket's plan: every repository that can start now, side
        // by side; else where the plan goes on, or the project's choice.
        $picked = $request->string('repository')->toString();
        $plan = $picked === '' ? AgentPlan::startable($issue, again: true) : [];
        $repository = $plan[0] ?? ($picked !== '' ? $picked : $issue->nextAgentRepository() ?? $issue->project->agentRepository());

        if (! in_array($repository, $issue->project->agentRepositories(), true)) {
            return back()->withErrors(['agent' => __('Claude can only be started in a repository linked to this project.')]);
        }

        try {
            $plan !== []
                ? $action->startPlan($issue, $this->currentUser($request), $plan, $request->context())
                : $action->handle($issue, $this->currentUser($request), $repository, context: $request->context());
        } catch (AgentRunFailed $failed) {
            return back()->withErrors(['agent' => $this->message($failed->getMessage(), $repository)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Claude is starting on this ticket.')]);

        return back();
    }

    private function message(string $reason, string $repository): string
    {
        return match ($reason) {
            'busy' => __('Claude was started on this ticket a few minutes ago. Wait for that run first.'),
            'missing' => __('The repository :repository has no :workflow workflow, or the token cannot see it.', ['repository' => $repository, 'workflow' => '.github/workflows/claude-ticket.yml']),
            'forbidden' => __('The GitHub token may not start workflows in :repository.', ['repository' => $repository]),
            default => __('GitHub did not start the workflow. Try again in a moment.'),
        };
    }
}
