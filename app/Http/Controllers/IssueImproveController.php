<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ImproveIssueAction;
use App\Models\Issue;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Integrations;
use App\Support\AgentRuns;
use Illuminate\Http\JsonResponse;

class IssueImproveController extends Controller
{
    public function __invoke(Issue $issue, ImproveIssueAction $action, Integrations $integrations): JsonResponse
    {
        $this->authorize('update', $issue);

        if (AgentRuns::active($issue) !== null) {
            return response()->json(['message' => AgentRuns::busyMessage()], 409);
        }

        abort_unless($integrations->claude($issue->project), 403);

        try {
            return response()->json(['description' => $action->handle($issue)]);
        } catch (TicketImproveFailed) {
            return response()->json(['message' => __('Claude could not improve this ticket. Try again in a moment.')], 502);
        }
    }
}
