<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ArchiveIssueAction;
use App\Actions\BulkUpdateIssuesAction;
use App\Actions\CreateIssueAction;
use App\Actions\LinkIssuesAction;
use App\Actions\MoveIssueToStateAction;
use App\Actions\ReorderIssueAction;
use App\Actions\SetIssueParentAction;
use App\Actions\StartStartableAgentRunsAction;
use App\Actions\WatchIssueAction;
use App\Enums\IssuePriority;
use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Http\Requests\ArchiveIssueRequest;
use App\Http\Requests\BulkUpdateIssuesRequest;
use App\Http\Requests\FilterIssuesRequest;
use App\Http\Requests\StoreIssueLinkRequest;
use App\Http\Requests\StoreIssueWebRequest;
use App\Http\Requests\UpdateIssueAzureBoardRequest;
use App\Http\Requests\UpdateIssueParentRequest;
use App\Http\Requests\UpdateIssueRequest;
use App\Http\Requests\UpdateIssueStateRequest;
use App\Http\Requests\UpdateIssueStatusRequest;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\AzureSync;
use App\Models\Comment;
use App\Models\Commit;
use App\Models\Issue;
use App\Models\IssueChatMessage;
use App\Models\IssueDescriptionRevision;
use App\Models\IssueLink;
use App\Models\IssueTemplate;
use App\Models\Label;
use App\Models\Note;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectType;
use App\Models\PullRequest;
use App\Models\SavedView;
use App\Models\User;
use App\Models\WorkflowState;
use App\Services\CurrentOrganization;
use App\Services\Integrations;
use App\Support\AgentPlan;
use App\Support\AgentRuns;
use App\Support\BacklogOrder;
use App\Support\BuildStatus\BuildStatusAccess;
use App\Support\Cast;
use App\Support\DevProgress;
use App\Support\IssueSearch;
use App\Support\ReadinessBudget;
use App\Support\Staleness;
use App\Support\TrustedOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class IssueController extends Controller
{
    /** Done cards the board ships before the lane asks for the rest. */
    private const BOARD_DONE_LIMIT = 50;

    public function index(FilterIssuesRequest $request, CurrentOrganization $current, ?Project $project = null): Response
    {
        $user = $this->currentUser($request);
        $organization = $current->for($user);
        $filters = $request->validated();

        if ($project !== null) {
            $this->authorize('view', $project);
            $filters['project_id'] = $project->id;
        }

        return Inertia::render('issues/Index', [
            'issues' => Issue::query()
                ->visibleTo($user)
                ->inOrganization($organization)
                ->notArchived()
                // An archived project's issues are hidden unless it is the project being
                // asked for by name, so they stop filling the list they were archived out
                // of while staying reachable at their own URL (TRACK-236).
                ->when($project === null && ! isset($filters['project_id']), fn (Builder $query) => $query->inActiveProject())
                ->withCount('children')
                ->withWatchers($user)
                ->with(['project', 'labels', 'assignee'])
                ->when($project?->id, fn (Builder $query, int $projectId) => $query->where('project_id', $projectId))
                ->when($request->string('search')->toString() ?: null, fn (Builder $query, string $search) => IssueSearch::apply($query, $search))
                ->when($request->integer('project_id') ?: null, fn (Builder $query, int $projectId) => $query->where('project_id', $projectId))
                ->when($request->string('status')->toString() ?: null, fn (Builder $query, string $status) => $query->where('status', $status))
                ->when($request->string('type')->toString() ?: null, fn (Builder $query, string $type) => $query->where('type', $type))
                ->when($request->string('priority')->toString() ?: null, fn (Builder $query, string $priority) => $query->where('priority', $priority))
                ->when($request->integer('label_id') ?: null, fn (Builder $query, int $labelId) => $query->whereHas('labels', fn (Builder $q) => $q->where('labels.id', $labelId)))
                ->when($request->string('azure_board')->toString() ?: null, fn (Builder $query, string $board) => $query->where('azure_board', $board))
                ->when($request->boolean('stale'), fn (Builder $query) => Staleness::scope($query))
                ->latest()
                ->get()
                ->map($this->serialize(...)),
            'azureBoards' => $this->azureBoards($project),
            'projects' => Project::query()
                ->visibleTo($user)
                ->inOrganization($organization)
                ->notArchived()
                ->orderBy('key')
                ->get()
                ->map(fn (Project $project) => [
                    'id' => $project->id,
                    'key' => $project->key,
                    'name' => $project->name,
                    'color' => $project->color,
                    'links' => $project->links(),
                ]),
            'epics' => $this->eligibleParents($user),
            'labels' => Label::query()->forOrganization($organization)->orderBy('name')->get(['id', 'name', 'color']),
            'filters' => $filters,
            'savedViews' => SavedView::query()
                ->where('user_id', $user->id)
                ->where(fn (Builder $query) => $query
                    ->whereNull('project_id')
                    ->when($project?->id, fn (Builder $q, int $projectId) => $q->orWhere('project_id', $projectId)))
                ->orderBy('name')
                ->get(['id', 'name', 'project_id', 'criteria']),
        ]);
    }

    public function search(Request $request, CurrentOrganization $current): JsonResponse
    {
        $user = $this->currentUser($request);
        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json([]);
        }

        $issues = IssueSearch::apply(
            Issue::query()
                ->visibleTo($user)
                ->inOrganization($current->for($user))
                ->with('project:id,key'),
            $term,
        )
            ->limit(15)
            ->get(['id', 'identifier', 'title', 'status', 'archived_at', 'project_id']);

        return response()->json($issues->map(fn (Issue $issue): array => [
            'identifier' => $issue->identifier,
            'title' => $issue->title,
            'status' => $issue->status->value,
            'projectKey' => $issue->project->key,
            'archived' => $issue->archived_at !== null,
        ])->all());
    }

    public function store(StoreIssueWebRequest $request, CreateIssueAction $action): RedirectResponse
    {
        $project = Project::where('id', $request->validated('project_id'))->firstOrFail();

        $this->authorize('createIssue', $project);

        $parent = $this->findParent($request->validated('parent_id'));
        // Title, type, priority and description are prefilled client-side and
        // editable; labels have no field on the form, so they come straight
        // off the template here.
        $template = $this->findTemplate($request->validated('template_id'));
        $priority = $request->validated('priority');

        $issue = $action->handle(
            project: $project,
            title: $request->string('title')->toString(),
            type: IssueType::from($request->string('type')->toString()),
            description: $request->string('description')->toString() ?: null,
            parent: $parent,
            owner: $this->currentUser($request),
            assignee: $request->filled('assignee_id') ? User::query()->find($request->integer('assignee_id')) : null,
            priority: $priority === null ? $template?->priority : IssuePriority::from(Cast::string($priority)),
            template: $template,
            assigneeName: $request->string('assignee_name')->toString() ?: null,
            reporterName: $request->string('reporter_name')->toString() ?: null,
        );

        if ($template !== null) {
            $issue->labels()->sync($template->labels->pluck('id')->all());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Issue created.')]);

        return to_route('issues.show', $issue);
    }

    public function show(Request $request, Issue $issue, Integrations $integrations): Response
    {
        $this->authorize('view', $issue);

        $issue->load([
            'project', 'owner', 'assignee', 'parent', 'labels', 'template',
            'children' => fn (Relation $query) => $query->orderBy('number'),
            'comments' => fn (Relation $query) => $query->with('user')->orderBy('created_at')->orderBy('id'),
            'links' => fn (Relation $query) => $query->with('relatedIssue')->orderBy('relation')->orderBy('id'),
            'pullRequests',
            'activities' => fn (Relation $query) => $query->with('user')->orderBy('created_at')->orderBy('id'),
            'commits' => fn (Relation $query) => $query->orderBy('committed_at')->orderBy('id'),
        ]);
        $issue->loadWatchers($this->currentUser($request));
        $epic = $issue->isEpic();

        return Inertia::render('issues/Show', [
            'issue' => $this->serialize($issue),
            'timeline' => $this->serializeTimeline($issue),
            'members' => $this->projectMembers($issue->project),
            'epics' => $this->eligibleParents($this->currentUser($request), $issue),
            'labels' => Label::query()->forProject($issue->project)->orderBy('name')->get(['id', 'name', 'color']),
            'canModerateComments' => $this->currentUser($request)->can('delete', $issue),
            'canArchive' => $this->currentUser($request)->can('update', $issue),
            'currentUserId' => $this->currentUser($request)->id,
            'attachments' => $this->serializeAttachments($this->currentUser($request), $issue),
            'azureBoardOptions' => $issue->azure_board === null ? [] : array_values(AzureSync::pushingFor($issue->project_id)?->teamsByArea() ?? []),
            'readiness' => $epic ? null : $this->serializeReadiness($issue),
            'chat' => $epic ? [] : $this->serializeChat($issue),
            'descriptionRevisions' => $issue->descriptionRevisions()->with('user')->latest('id')->limit(30)->get()
                ->map(fn (IssueDescriptionRevision $revision): array => [
                    'id' => $revision->id,
                    'description' => $revision->description ?? '',
                    'reason' => $revision->reason,
                    'createdAt' => $revision->created_at->toIso8601String(),
                    'user' => $revision->user?->name,
                ])->all(),
            'canCheckReadiness' => ! $epic && $this->currentUser($request)->can('update', $issue)
                && $integrations->claude($issue->project),
            // Claude builds an epic's sub-issues, never the epic itself.
            'agentRepository' => ! $epic && $this->currentUser($request)->can('update', $issue->project) && $integrations->agent($issue->project)
                ? $issue->nextAgentRepository() ?? $issue->project->agentRepository()
                : null,
            'agentRepositories' => $this->currentUser($request)->can('update', $issue->project) && $integrations->agent($issue->project)
                ? $issue->project->agentRepositories()
                : [],
        ]);
    }

    /** What the build did, shown between the messages in the AI tab's chat. */
    private const array CHAT_EVENTS = ['agent_started', 'agent_finished', 'pr_opened', 'pr_merged', 'linked'];

    /**
     * The ticket's chat with Claude, with what the build did in between, in
     * order: the latest 100 messages and the events since the first of them.
     *
     * @return list<array<string, mixed>>
     */
    private function serializeChat(Issue $issue): array
    {
        $messages = $issue->chatMessages()->with(['user', 'pullRequest.approver'])->latest('id')->limit(100)->get()->reverse()
            ->map(fn (IssueChatMessage $message): array => [
                'id' => "message-{$message->id}",
                'messageId' => $message->id,
                'kind' => 'message',
                'role' => $message->role,
                'author' => $message->user?->name,
                'body' => $message->body,
                'changed' => array_keys($message->change ?? []),
                'undone' => $message->undone_at !== null,
                'pullRequest' => $message->pullRequest === null ? null : [
                    'id' => $message->pullRequest->id,
                    'number' => $message->pullRequest->number,
                    'url' => $message->pullRequest->url,
                    'repository' => $message->pullRequest->repository,
                    'state' => $message->pullRequest->state?->value,
                    'checks' => $message->pullRequest->checks,
                    'risk' => $message->pullRequest->risk ?? [],
                    'approvedBy' => $message->pullRequest->approved_at === null ? null : ($message->pullRequest->approver->name ?? __('A former member')),
                ],
                'createdAt' => $message->created_at->toIso8601String(),
            ]);

        $events = $issue->activities
            ->filter(fn (Activity $activity): bool => in_array($activity->type, self::CHAT_EVENTS, true)
                && ($activity->type !== 'linked' || ($activity->data['relation'] ?? null) === IssueRelation::BlockedBy->value))
            ->map(fn (Activity $activity): array => [
                'id' => "event-{$activity->id}",
                'kind' => 'event',
                'type' => $activity->type,
                'data' => $activity->data,
                'author' => $activity->user?->name,
                'createdAt' => $activity->created_at->toIso8601String(),
            ]);

        return array_values($messages->concat($events)->sortBy('createdAt')->all());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeReadiness(Issue $issue): ?array
    {
        $readiness = $issue->readiness;

        if ($readiness === null) {
            return null;
        }

        return [
            'ready' => $readiness['ready'],
            'canStart' => $readiness['can_start'] ?? $readiness['ready'],
            'score' => $readiness['score'] ?? null,
            // Checks from before the checklist have none.
            'criteria' => $readiness['criteria'] ?? null,
            'summary' => $readiness['summary'],
            // One list of what keeps it from ready; null for checks from before gaps, which show missing and questions.
            'gaps' => $readiness['gaps'] ?? null,
            'missing' => $readiness['missing'],
            'questions' => $readiness['questions'],
            // Checks from before suggestions existed have none.
            'suggestions' => $readiness['suggestions'] ?? array_fill(0, count($readiness['questions']), ''),
            // Who answers each question, and which repository it is about; '' for checks from before these.
            'questionKinds' => $readiness['question_kinds'] ?? array_fill(0, count($readiness['questions']), ''),
            'questionRepositories' => $readiness['question_repositories'] ?? array_fill(0, count($readiness['questions']), ''),
            // What to add per point that is not met yet; checks from before advice have none.
            'advice' => (object) ($readiness['advice'] ?? []),
            // The repositories it is built in, in order; empty when the check named none.
            'repositories' => ($readiness['repositories'] ?? []) === [] ? [] : $issue->agentRepositoryPlan(),
            // Where each of those is, and what it waits on; empty for a plan of one.
            'repositorySteps' => ($readiness['repositories'] ?? []) === [] ? [] : AgentPlan::steps($issue),
            'blockerSuggestions' => $this->blockerSuggestions($issue, $readiness['depends_on'] ?? []),
            'checkedAt' => $readiness['checked_at'],
            'checkedBy' => User::query()->whereKey($readiness['checked_by'])->value('name'),
            'posted' => $readiness['posted'],
            'stale' => $issue->readinessOutdated(),
        ];
    }

    /**
     * The tickets the check says this one waits on that a person could still
     * link as blockers: open, not archived, and not linked to it in any way
     * yet. Nothing is linked until someone clicks.
     *
     * @param  array<mixed>  $dependsOn
     * @return list<array{identifier: string, title: string}>
     */
    private function blockerSuggestions(Issue $issue, array $dependsOn): array
    {
        if ($dependsOn === []) {
            return [];
        }

        $linked = $issue->links->pluck('related_issue_id')->all();

        $open = Issue::query()
            ->where('project_id', $issue->project_id)
            ->whereIn('identifier', $dependsOn)
            ->whereKeyNot($issue->id)
            ->whereNotIn('id', $linked)
            ->whereNull('archived_at')
            ->where('status', '!=', IssueStatus::Done->value)
            ->pluck('title', 'identifier');

        $suggestions = [];

        foreach ($dependsOn as $identifier) {
            if (is_string($identifier) && $open->has($identifier)) {
                $suggestions[] = ['identifier' => $identifier, 'title' => Cast::string($open->get($identifier))];
            }
        }

        return $suggestions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeAttachments(User $viewer, Issue $issue): array
    {
        return $issue->attachments()
            ->with('user')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->each(fn (Attachment $attachment) => $attachment->setRelation('issue', $issue))
            ->map(fn (Attachment $attachment): array => [
                'id' => $attachment->id,
                'name' => $attachment->name,
                'size' => $attachment->size,
                'isImage' => $attachment->isImage(),
                'url' => route('issues.attachments.show', ['issue' => $issue->identifier, 'attachment' => $attachment->id]),
                'user' => $this->serializeUser($attachment->user),
                'createdAt' => $attachment->created_at->toIso8601String(),
                'canDelete' => $viewer->can('delete', $attachment),
            ])
            ->all();
    }

    /**
     * The issue's comments, activity events and commits, merged chronologically.
     *
     * @return array<int, array<string, mixed>>
     */
    private function serializeTimeline(Issue $issue): array
    {
        $comments = $issue->comments->map(fn (Comment $comment): array => [
            'kind' => 'comment',
            'id' => $comment->id,
            'createdAt' => $comment->created_at->toIso8601String(),
            'editedAt' => $comment->edited_at?->toIso8601String(),
            'user' => $this->serializeUser($comment->user),
            'authorName' => $comment->author_name,
            'body' => $comment->body,
        ]);

        $activities = $issue->activities->map(fn (Activity $activity): array => [
            'kind' => 'activity',
            'id' => $activity->id,
            'createdAt' => $activity->created_at->toIso8601String(),
            'user' => $this->serializeUser($activity->user),
            'type' => $activity->type,
            'data' => $activity->data,
        ]);

        $commits = $issue->commits->map(fn (Commit $commit): array => [
            'kind' => 'commit',
            'id' => $commit->id,
            'createdAt' => $commit->committed_at->toIso8601String(),
            'sha' => $commit->sha,
            'shortSha' => substr($commit->sha, 0, 7),
            'message' => $commit->message,
            'url' => $commit->url,
            'authorName' => $commit->author_name,
        ]);

        return $comments->concat($activities)->concat($commits)
            ->sortBy('createdAt')
            ->values()
            ->all();
    }

    public function update(UpdateIssueRequest $request, Issue $issue): RedirectResponse
    {
        $this->authorize('update', $issue);

        $issue->update(collect($request->validated())->except(['labels'])->all());
        $issue->syncLabelsWithActivity($this->intList($request->validated('labels', [])));

        // The detail page autosaves on every change, so a toast per save would be noise —
        // it shows an inline saved indicator instead.
        return to_route('issues.show', $issue);
    }

    public function board(Request $request, CurrentOrganization $current, Integrations $integrations, StartStartableAgentRunsAction $startable, ?Project $project = null): Response
    {
        if ($project !== null) {
            $this->authorize('view', $project);
        }

        $user = $this->currentUser($request);
        $organization = $current->for($user);
        $showArchived = $request->boolean('archived');
        $onBoard = Issue::query()
            ->visibleTo($user)
            ->inOrganization($organization)
            ->when(! $showArchived, fn (Builder $query) => $query->notArchived())
            ->when($project === null, fn (Builder $query) => $query->inActiveProject());
        // Id subqueries rather than scopes inside the relations: the children
        // count is a self-join where visibleTo's `issues.` columns would bind
        // to the parent row instead of the child.
        $visibleIds = Issue::query()->visibleTo($user)->inOrganization($organization)->select('issues.id');

        // Done grows forever, so by default only the most recently closed
        // cards ship; the lane offers the rest on request (?done=all).
        $allDone = $request->query('done') === 'all';
        $done = (clone $onBoard)
            ->where('status', IssueStatus::Done->value)
            ->when($project?->id, fn (Builder $query, int $projectId) => $query->where('project_id', $projectId));
        $olderDone = $allDone ? 0 : max(0, (clone $done)->count() - self::BOARD_DONE_LIMIT);
        if (! $allDone) {
            $recentDoneIds = (clone $done)
                ->select('issues.id')
                ->orderByDesc('closed_at')
                ->orderByDesc('updated_at')
                ->orderByDesc('issues.id')
                ->limit(self::BOARD_DONE_LIMIT)
                ->pluck('issues.id')
                ->all();
            $onBoard->where(fn (Builder $query) => $query
                ->where('status', '!=', IssueStatus::Done->value)
                ->orWhereIn('issues.id', $recentDoneIds));
        }

        $boardIds = (clone $onBoard)->select('issues.id');

        return Inertia::render('issues/Board', [
            'issues' => $onBoard
                // The epic panel and the chips on child cards name the parent,
                // so it must pass the same filters as the cards themselves.
                ->withCount(['children' => fn (Builder $children) => $children->whereIn($children->qualifyColumn('id'), $visibleIds), 'commits'])
                ->withWatchers($user)
                ->with(['project', 'labels', 'assignee', 'openBlockers', 'parent' => fn (Relation $parent) => $parent->whereIn('issues.id', $boardIds)])
                ->when($project?->id, fn (Builder $query, int $projectId) => $query->where('project_id', $projectId))
                // Position first, then creation date as the tiebreak so lanes
                // that have never been reordered look exactly as they did.
                ->inBoardOrder()
                ->get()
                // The backlog leads with what Claude can start, as auto-start
                // takes it; the other lanes keep the board order.
                ->pipe(BacklogOrder::sort(...))
                // A parent filtered off the board is marked without naming it,
                // so the card can refuse drops that Undo would get wrong.
                ->map(fn (Issue $issue): array => [
                    ...$this->serialize($issue),
                    ...($issue->parent_id !== null && $issue->parent === null ? ['parent' => ['offBoard' => true]] : []),
                    // The group the backlog lane sorts it in, for its divider.
                    'backlogGroup' => $issue->status === IssueStatus::Backlog ? BacklogOrder::group($issue) : null,
                ]),
            'project' => $project === null ? null : [
                'key' => $project->key,
                'name' => $project->name,
                'links' => $project->links(),
            ],
            'workflowStates' => $this->boardStates($project, $organization),
            'showArchived' => $showArchived,
            'olderDone' => $olderDone,
            'azureBoards' => $this->azureBoards($project),
            'readinessAuto' => $project !== null && $integrations->claude($project) ? [
                'enabled' => $project->readiness_auto,
                'canToggle' => $user->can('update', $project),
                'paused' => $project->readiness_auto && ReadinessBudget::spent($project),
            ] : null,
            'notes' => $this->boardNotes($user, $organization, $project),
            'agent' => $project !== null && $integrations->agent($project) && $user->can('update', $project) ? [
                'repository' => $project->agentRepository(),
                'startable' => $startable->startable($project)->count(),
                'autoStart' => [
                    'enabled' => $project->agent_auto_start,
                    'maxRunning' => $project->agent_max_running,
                ],
                'autoMerge' => $project->auto_merge_low_risk,
            ] : null,
            // The link to the build status, and whether the cards ask for their build badges.
            'buildStatus' => $organization !== null
                && $organization->id === TrustedOrganization::id()
                && filled(config('services.github.agent_token'))
                && BuildStatusAccess::allows($user),
        ]);
    }

    /**
     * The newest-edited notes of the project in view, or of every active
     * project the user can see. Titles only: the body stays on the note page.
     *
     * @return array<int, array{id: int, title: string, projectKey: string, projectName: string, synced: bool, updatedAt: string}>
     */
    private function boardNotes(User $user, ?Organization $organization, ?Project $project): array
    {
        return Note::query()
            ->visibleTo($user, $organization)
            ->when($project !== null, fn (Builder $query) => $query->where('project_id', $project?->id))
            ->when($project === null, fn (Builder $query) => $query->whereHas('project', fn (Builder $p) => $p->notArchived()))
            ->select(['id', 'project_id', 'title', 'source_path', 'updated_at'])
            ->with('project:id,key,name')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Note $note): array => [
                'id' => $note->id,
                'title' => $note->title,
                'projectKey' => $note->project->key,
                'projectName' => $note->project->name,
                'synced' => $note->isSynced(),
                'updatedAt' => $note->updated_at->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * The lanes the board renders: the viewed project's type, or the
     * organization's default type when viewing all projects. Empty means the
     * board falls back to the legacy status columns.
     *
     * @return list<array<string, mixed>>
     */
    private function boardStates(?Project $project, ?Organization $organization): array
    {
        $type = $project !== null
            ? $project->projectType
            : ProjectType::query()
                ->where('organization_id', $organization?->id)
                ->where('is_default', true)
                ->first();

        if ($type === null) {
            return [];
        }

        return array_values($type->states
            ->map(fn (WorkflowState $state): array => [
                'id' => $state->id,
                'name' => $state->name,
                'color' => $state->color,
                'category' => $state->category->value,
            ])
            ->all());
    }

    public function updateState(UpdateIssueStateRequest $request, Issue $issue, MoveIssueToStateAction $action, ReorderIssueAction $reorder): RedirectResponse
    {
        $this->authorize('update', $issue);

        $state = WorkflowState::query()->findOrFail($request->integer('workflow_state_id'));

        $action->handle($issue, $state);

        // Dropping between lanes should land where it was dropped, not at a
        // position inherited from the lane it came from.
        $reorder->handle($issue->refresh(), $this->anchorFor($request));

        return back();
    }

    public function updateParent(UpdateIssueParentRequest $request, Issue $issue, SetIssueParentAction $action): RedirectResponse
    {
        $action->handle($issue, $request->parentIssue());

        return back();
    }

    public function reorder(Request $request, Issue $issue, ReorderIssueAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);

        $action->handle($issue, $this->anchorFor($request));

        return back();
    }

    /**
     * The issue a drop landed after, addressed by identifier like everything
     * else. Null means the top of the lane.
     *
     * Authorized: without this, ordering against an arbitrary issue would
     * confirm whether it exists in a project the actor cannot see.
     */
    private function anchorFor(Request $request): ?int
    {
        $identifier = $request->string('after')->toString();

        if ($identifier === '') {
            return null;
        }

        $anchor = Issue::query()->where('identifier', $identifier)->firstOrFail();

        $this->authorize('view', $anchor);

        return $anchor->id;
    }

    public function updateStatus(UpdateIssueStatusRequest $request, Issue $issue): RedirectResponse
    {
        $this->authorize('update', $issue);

        $status = IssueStatus::from($request->string('status')->toString());

        $issue->forceFill([
            'status' => $status,
            'closed_at' => $status === IssueStatus::Done ? now() : null,
        ])->save();

        return back();
    }

    public function updateAzureBoard(UpdateIssueAzureBoardRequest $request, Issue $issue): RedirectResponse
    {
        $issue->forceFill(['azure_board' => $request->string('board')->toString()])->save();

        return back();
    }

    public function archive(ArchiveIssueRequest $request, Issue $issue, ArchiveIssueAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);

        $action->handle($issue, $request->string('reason')->toString() ?: null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Issue archived.')]);

        return back();
    }

    public function unarchive(Issue $issue, ArchiveIssueAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);

        $action->unarchive($issue);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Issue unarchived.')]);

        return back();
    }

    public function watch(Request $request, Issue $issue, WatchIssueAction $action): RedirectResponse
    {
        $this->authorize('view', $issue);

        $action->watch($issue, $this->currentUser($request));

        return back();
    }

    public function unwatch(Request $request, Issue $issue, WatchIssueAction $action): RedirectResponse
    {
        $this->authorize('view', $issue);

        $action->unwatch($issue, $this->currentUser($request));

        return back();
    }

    public function bulk(BulkUpdateIssuesRequest $request, BulkUpdateIssuesAction $action): RedirectResponse
    {
        $result = $action->handle($request->identifiers(), $request->changes(), $this->currentUser($request));

        Inertia::flash('toast', [
            'type' => $result['skipped'] === [] ? 'success' : 'error',
            'message' => $result['skipped'] === []
                ? __(':count issues updated.', ['count' => count($result['updated'])])
                : __(':updated updated, :skipped skipped.', [
                    'updated' => count($result['updated']),
                    'skipped' => count($result['skipped']),
                ]),
        ]);

        return back();
    }

    public function link(StoreIssueLinkRequest $request, Issue $issue, LinkIssuesAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);

        $related = Issue::query()->where('identifier', $request->string('issue')->toString())->firstOrFail();

        // Both ends must be visible to the actor, or a link becomes a way to
        // learn that an issue exists in a project you cannot see.
        $this->authorize('view', $related);

        $action->handle($issue, $related, IssueRelation::from($request->string('relation')->toString()), $this->currentUser($request));

        return back();
    }

    public function unlink(Request $request, Issue $issue, IssueLink $link, LinkIssuesAction $action): RedirectResponse
    {
        $this->authorize('update', $issue);

        abort_unless($link->issue_id === $issue->id, 404);

        $action->unlink($issue, $link->relatedIssue, $link->relation);

        return back();
    }

    private function findTemplate(mixed $templateId): ?IssueTemplate
    {
        return $templateId === null
            ? null
            : IssueTemplate::query()->with('labels')->whereKey(Cast::int($templateId))->first();
    }

    private function findParent(mixed $parentId): ?Issue
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }

        return Issue::query()->where('id', $parentId)->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function eligibleParents(User $user, ?Issue $excluding = null): array
    {
        return Issue::query()
            ->visibleTo($user)
            ->whereNull('parent_id')
            ->when($excluding?->id, fn ($query, int $id) => $query->where('id', '!=', $id))
            ->notArchived()
            ->orderBy('identifier')
            ->get(['id', 'identifier', 'title'])
            ->map(fn (Issue $issue) => [
                'id' => $issue->id,
                'identifier' => $issue->identifier,
                'title' => $issue->title,
            ])
            ->all();
    }

    /**
     * The Azure boards a project's issues sit on, for its board filter. Only
     * within one project: board names mean nothing across projects.
     *
     * @return list<string>
     */
    private function azureBoards(?Project $project): array
    {
        if ($project === null) {
            return [];
        }

        return Cast::strings(Issue::query()
            ->where('project_id', $project->id)
            ->whereNotNull('azure_board')
            ->distinct()
            ->orderBy('azure_board')
            ->pluck('azure_board')
            ->all());
    }

    private function githubRepoBase(Issue $issue): ?string
    {
        if ($issue->github_pr_url !== null
            && preg_match('#^(https?://github\.com/[^/]+/[^/]+)/pull/#', $issue->github_pr_url, $matches) === 1) {
            return $matches[1];
        }

        return $issue->project->primaryRepoBase();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeUser(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function projectMembers(Project $project): array
    {
        return array_values($project->members()
            ->orderBy('name')
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Issue $issue): array
    {
        $repoBase = $this->githubRepoBase($issue);

        $children = $issue->children_count
            ?? ($issue->relationLoaded('children') ? $issue->children->count() : 0);
        $epic = $children > 0;

        return [
            'id' => $issue->id,
            'identifier' => $issue->identifier,
            'title' => $issue->title,
            'description' => $issue->description,
            'technical' => $issue->technical,
            'type' => $issue->type->value,
            'template' => $issue->relationLoaded('template') && $issue->template !== null
                ? ['name' => $issue->template->name]
                : null,
            'priority' => $issue->priority->value,
            'status' => $issue->status->value,
            'workflowStateId' => $issue->workflow_state_id,
            'branchName' => $issue->branch_name,
            'branchUrl' => $repoBase !== null ? $repoBase.'/tree/'.$issue->branch_name : null,
            'commitsUrl' => $repoBase !== null ? $repoBase.'/commits/'.$issue->branch_name : null,
            'githubPrUrl' => $issue->github_pr_url,
            // The run building the ticket now, which locks its title and description.
            'activeAgentRun' => $issue->relationLoaded('activities')
                ? (fn (?array $run): ?array => $run === null ? null : [
                    'url' => $run['url'],
                    'repository' => $run['repository'],
                    'startedAt' => $run['started_at']->toIso8601String(),
                ])(AgentRuns::active($issue))
                : null,
            // From the timeline, so only where it was loaded (the issue page).
            'agentRuns' => $issue->relationLoaded('activities')
                ? array_map(fn (array $run): array => [
                    'url' => $run['url'],
                    'repository' => $run['repository'],
                    'startedAt' => $run['started_at']->toIso8601String(),
                    'state' => $run['state'],
                    'finishedAt' => $run['finished_at']?->toIso8601String(),
                ], AgentRuns::from($issue->activities))
                : null,
            // Only where they were loaded (the issue page), so lists stay one query.
            'pullRequests' => $issue->relationLoaded('pullRequests')
                ? $issue->pullRequests->map(fn (PullRequest $pullRequest): array => $pullRequest->toPayload())->values()->all()
                : null,
            'project' => [
                'key' => $issue->project->key,
                'name' => $issue->project->name,
            ],
            'owner' => $this->serializeUser($issue->relationLoaded('owner') ? $issue->owner : null),
            'reporterName' => $issue->reporter_name,
            'externalReporter' => $issue->external_reporter,
            'originatingReport' => $issue->originatingReport(),
            'links' => $issue->relationLoaded('links') ? $issue->links->map(fn (IssueLink $link) => [
                'id' => $link->id,
                'relation' => $link->relation->value,
                'label' => $link->relation->label(),
                'issue' => [
                    'identifier' => $link->relatedIssue->identifier,
                    'title' => $link->relatedIssue->title,
                    'status' => $link->relatedIssue->status->value,
                ],
            ])->all() : [],
            // Loaded with the query (Issue::withWatchers / loadWatchers), not per issue.
            'watcherCount' => Cast::int($issue->getAttribute('watcher_count')),
            'watching' => (bool) $issue->getAttribute('watching'),
            'assignee' => $this->serializeUser($issue->relationLoaded('assignee') ? $issue->assignee : null),
            'assigneeName' => $issue->assignee_name,
            'createdAt' => $issue->created_at?->toIso8601String(),
            'archivedAt' => $issue->archived_at?->toIso8601String(),
            'archiveReason' => $issue->archive_reason,
            'azureBoard' => $issue->azure_board,
            // An epic is never checked: an older check on it is not shown.
            'ready' => $epic ? null : $issue->readiness['ready'] ?? null,
            'readinessScore' => $epic ? null : $issue->readiness['score'] ?? null,
            'readinessCanStart' => $epic ? null : $issue->readiness['can_start'] ?? $issue->readiness['ready'] ?? null,
            // Only where the blockers were loaded (the board), so other pages send null.
            'blockedBy' => $issue->relationLoaded('openBlockers')
                ? $issue->openBlockers->map(fn (Issue $blocker): string => $blocker->identifier)->values()->all()
                : null,
            // Only where the commits were counted (the board), so other pages send null.
            'devProgress' => $issue->getAttribute('commits_count') === null
                ? null
                : DevProgress::percent($issue->status, Cast::int($issue->getAttribute('commits_count')), $issue->github_pr_url),
            'childrenCount' => $children,
            'childrenDoneCount' => Cast::int($issue->getAttribute('children_done_count') ?? 0),
            'parent' => $issue->relationLoaded('parent') && $issue->parent !== null ? [
                'id' => $issue->parent->id,
                'identifier' => $issue->parent->identifier,
                'title' => $issue->parent->title,
            ] : null,
            'children' => $issue->relationLoaded('children') ? $issue->children->map(fn (Issue $child) => [
                'identifier' => $child->identifier,
                'title' => $child->title,
                'status' => $child->status->value,
            ])->all() : [],
            'labels' => $issue->relationLoaded('labels') ? $issue->labels->map(fn (Label $label) => [
                'id' => $label->id,
                'name' => $label->name,
                'color' => $label->color->value,
            ])->all() : [],
            'comments' => $issue->relationLoaded('comments') ? $issue->comments->map(fn (Comment $comment) => [
                'id' => $comment->id,
                'body' => $comment->body,
                'createdAt' => $comment->created_at->toIso8601String(),
                'editedAt' => $comment->edited_at?->toIso8601String(),
                'user' => $this->serializeUser($comment->relationLoaded('user') ? $comment->user : null),
            ])->all() : [],
        ];
    }
}
