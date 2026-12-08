<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateTicketsFromNoteAction;
use App\Actions\DraftTicketsFromNoteAction;
use App\Http\Requests\CreateTicketsFromNoteRequest;
use App\Models\Note;
use App\Models\Project;
use App\Services\Integrations;
use App\Services\Planning\TicketPlanFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class NoteTicketsController extends Controller
{
    public function draft(Project $project, Note $note, DraftTicketsFromNoteAction $action, Integrations $integrations): JsonResponse
    {
        $this->authorize('view', $note);
        $this->authorize('createIssue', $project);

        abort_unless($integrations->readinessCheck($project->organization), 403);

        try {
            return response()->json(['tickets' => $action->handle($note)]);
        } catch (TicketPlanFailed) {
            return response()->json(['message' => __('Claude could not read this note. Try again in a moment.')], 502);
        }
    }

    public function store(CreateTicketsFromNoteRequest $request, Project $project, Note $note, CreateTicketsFromNoteAction $action): RedirectResponse
    {
        $this->authorize('view', $note);
        $this->authorize('createIssue', $project);

        $created = $action->handle($note, $this->currentUser($request), $request->tickets());

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(':count ticket created.|:count tickets created.', count($created), ['count' => count($created)])]);

        return back();
    }
}
