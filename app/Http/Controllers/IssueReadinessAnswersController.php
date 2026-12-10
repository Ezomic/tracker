<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\FoldReadinessAnswersAction;
use App\Http\Requests\FoldReadinessAnswersRequest;
use App\Models\Issue;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Integrations;
use App\Support\AgentRuns;
use Illuminate\Http\JsonResponse;

class IssueReadinessAnswersController extends Controller
{
    public function __invoke(FoldReadinessAnswersRequest $request, Issue $issue, FoldReadinessAnswersAction $action, Integrations $integrations): JsonResponse
    {
        $this->authorize('update', $issue);

        if (AgentRuns::active($issue) !== null) {
            return response()->json(['message' => AgentRuns::busyMessage()], 409);
        }

        abort_unless($integrations->claude($issue->project), 403);

        try {
            return response()->json(['description' => $action->handle($issue, $request->description(), $request->answers())]);
        } catch (TicketImproveFailed) {
            return response()->json(['message' => __('Claude could not work the answers into the ticket. They were added under Decisions instead.')], 502);
        }
    }
}
