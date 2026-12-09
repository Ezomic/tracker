<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DraftAgentContextAction;
use App\Http\Requests\DraftAgentContextRequest;
use App\Models\Issue;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Services\Integrations;
use Illuminate\Http\JsonResponse;

class IssueAgentContextController extends Controller
{
    public function __invoke(DraftAgentContextRequest $request, Issue $issue, DraftAgentContextAction $action, Integrations $integrations): JsonResponse
    {
        abort_unless($integrations->agent($issue->project) && $integrations->claude($issue->project), 403);

        try {
            return response()->json($action->handle($issue, $request->repository($issue), $request->boolean('clean')));
        } catch (AgentContextDraftFailed) {
            return response()->json(['message' => __('AI could not draft context for this run. Write your own, or leave it empty.')], 502);
        }
    }
}
