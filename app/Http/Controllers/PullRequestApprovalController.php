<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ApprovePullRequestAction;
use App\Models\Issue;
use App\Models\PullRequest;
use App\Services\Integrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PullRequestApprovalController extends Controller
{
    /**
     * Approve a pull request of the ticket: the tracker merges it once its
     * checks pass. Only someone who may edit the ticket, and only in a
     * project the agent token can merge in.
     */
    public function store(Request $request, Issue $issue, PullRequest $pullRequest, ApprovePullRequestAction $approve, Integrations $integrations): RedirectResponse
    {
        $this->authorize('update', $issue);
        abort_unless($pullRequest->issue_id === $issue->id && $integrations->agent($issue->project), 404);

        if (! $pullRequest->isOpen()) {
            return back()->withErrors(['chat' => __('This pull request is no longer open.')]);
        }

        $approve->handle($pullRequest, $this->currentUser($request));

        return back();
    }
}
