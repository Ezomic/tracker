<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CheckIssueReadinessAction;
use App\Actions\PostReadinessQuestionsAction;
use App\Models\Issue;
use App\Services\Integrations;
use App\Services\Readiness\ReadinessCheckFailed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class IssueReadinessController extends Controller
{
    public function __construct(private readonly Integrations $integrations) {}

    public function store(Request $request, Issue $issue, CheckIssueReadinessAction $action): RedirectResponse
    {
        $this->authorizeCheck($issue);

        if ($issue->isEpic()) {
            return back()->withErrors(['readiness' => __('An epic is not checked: check its sub-issues.')]);
        }

        try {
            $action->handle($issue, $this->currentUser($request));
        } catch (ReadinessCheckFailed) {
            return back()->withErrors(['readiness' => __('Claude could not check this ticket. Try again in a moment.')]);
        }

        return back();
    }

    public function comment(Request $request, Issue $issue, PostReadinessQuestionsAction $action): RedirectResponse
    {
        $this->authorizeCheck($issue);

        $action->handle($issue, $this->currentUser($request));

        return back();
    }

    private function authorizeCheck(Issue $issue): void
    {
        $this->authorize('update', $issue);

        abort_unless($this->integrations->claude($issue->project), 403);
    }
}
