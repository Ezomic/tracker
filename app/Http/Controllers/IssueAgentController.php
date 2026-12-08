<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\StartAgentRunAction;
use App\Models\Issue;
use App\Services\GitHub\AgentRunFailed;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class IssueAgentController extends Controller
{
    public function store(Request $request, Issue $issue, StartAgentRunAction $action, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $issue->project);

        $repository = $issue->project->agentRepository();
        abort_unless($repository !== null && $integrations->agent($issue->project), 403);

        try {
            $action->handle($issue, $this->currentUser($request), $repository);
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
