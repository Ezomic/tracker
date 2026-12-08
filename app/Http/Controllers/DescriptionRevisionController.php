<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\RecordDescriptionRevisionAction;
use App\Http\Requests\StoreDescriptionRevisionRequest;
use App\Models\Issue;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;

class DescriptionRevisionController extends Controller
{
    /**
     * Keep the current description before the page replaces it with Claude's
     * rewrite or an older version, so that step can be undone too.
     */
    public function store(StoreDescriptionRevisionRequest $request, Issue $issue, RecordDescriptionRevisionAction $action): JsonResponse
    {
        $this->authorize('update', $issue);

        $action->handle($issue, $issue->description, $this->currentUser($request), Cast::string($request->validated('reason')));

        return response()->json(status: 201);
    }
}
