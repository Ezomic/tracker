<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\StartAgentRunAction;
use App\Http\Requests\StartAgentRunRequest;
use App\Models\Issue;
use App\Services\GitHub\AgentRunFailed;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class IssueAgentController extends Controller
{
    public function store(StartAgentRunRequest $request, Issue $issue, StartAgentRunAction $action, Integrations $integrations): RedirectResponse
    {
        abort_unless($integrations->agent($issue->project), 403);

        // Any linked repository may be picked for this run; the project's choice is the default.
        $repository = $request->string('repository')->toString() ?: $issue->project->agentRepository();

        if (! in_array($repository, $issue->project->agentRepositories(), true)) {
            return back()->withErrors(['agent' => __('Claude can only be started in a repository linked to this project.')]);
        }

        $clean = $request->boolean('clean');

        try {
            $run = $action->handle($issue, $this->currentUser($request), $repository, context: $request->context(), clean: $clean);
        } catch (AgentRunFailed $failed) {
            return back()->withErrors(['agent' => $this->message($failed->getMessage(), $repository)]);
        }

        Inertia::flash('toast', match (true) {
            $run->replacedPullRequest !== null && ! $run->replacedClosed => ['type' => 'warning', 'message' => __('Claude is starting clean on a new branch. Close the earlier pull request by hand: :url', ['url' => $run->replacedPullRequest])],
            $clean => ['type' => 'success', 'message' => __('Claude is starting clean on a new branch.')],
            default => ['type' => 'success', 'message' => __('Claude is starting on this ticket.')],
        });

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
