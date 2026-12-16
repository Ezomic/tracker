<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IssuePriority;
use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Observers\IssueObserver;
use App\Support\Cast;
use App\Support\RelatedTickets;
use Database\Factories\IssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $project_id
 * @property int|null $owner_id
 * @property int|null $assignee_id
 * @property string|null $assignee_name
 * @property string|null $reporter_name
 * @property int|null $parent_id
 * @property int $number
 * @property string $identifier
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property string|null $technical
 * @property IssueType $type
 * @property int|null $template_id
 * @property string|null $source
 * @property string|null $external_ref
 * @property string|null $external_reporter
 * @property string|null $azure_board
 * @property int|null $azure_rev
 * @property array{title: string, description: string|null, description_hash: string|null, state: string, parent: int|null, board: string}|null $azure_synced
 * @property array{ready: bool, can_start?: bool, score?: int|null, criteria?: array<string, string>, summary: string, gaps?: list<array{criterion: string, problem: string, question: string, suggestion: string, kind: string, repository: string, waits_on: string}>, missing: list<string>, questions: list<string>, suggestions?: list<string>, question_kinds?: list<string>, question_repositories?: list<string>, advice?: array<string, string>, repositories?: list<string>, repository_needs?: array<string, list<string>>, depends_on?: list<string>, fingerprint: string, related?: string, checked_at: string, checked_by: int|null, posted: bool}|null $readiness
 * @property IssuePriority $priority
 * @property IssueStatus $status
 * @property int|null $workflow_state_id
 * @property string $branch_name
 * @property string|null $github_pr_url
 * @property int $board_position
 * @property Carbon|null $closed_at
 * @property Carbon|null $archived_at
 * @property string|null $archive_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read User|null $owner
 * @property-read User|null $assignee
 * @property-read Issue|null $parent
 * @property-read IssueTemplate|null $template
 */
// owner_id is deliberately not fillable: it is stamped once, at creation.
#[ObservedBy([IssueObserver::class])]
#[Fillable(['title', 'description', 'technical', 'type', 'priority', 'parent_id', 'assignee_id', 'assignee_name', 'reporter_name'])]
class Issue extends Model
{
    /** @use HasFactory<IssueFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The board lane this issue sits in, from its project's type. Nullable
     * until the workflow-states cutover completes; `status` stays authoritative.
     *
     * @return BelongsTo<WorkflowState, $this>
     */
    public function workflowState(): BelongsTo
    {
        return $this->belongsTo(WorkflowState::class);
    }

    /**
     * The reporter — stamped when the issue is filed.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsTo<Issue, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'parent_id');
    }

    /**
     * The template this issue was filed from, if any.
     *
     * @return BelongsTo<IssueTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(IssueTemplate::class);
    }

    /**
     * @return HasMany<Issue, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Issue::class, 'parent_id');
    }

    /**
     * The tickets this one waits on that are not done yet. Load it eagerly
     * only: inside whereHas the self-join would bind `issues.status` to the
     * outer row.
     *
     * @return BelongsToMany<Issue, $this>
     */
    public function openBlockers(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_links', 'issue_id', 'related_issue_id')
            ->wherePivot('relation', IssueRelation::BlockedBy->value)
            ->where('issues.status', '!=', IssueStatus::Done->value);
    }

    /**
     * @return BelongsToMany<Label, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class);
    }

    /**
     * Sync labels while recording a label_added / label_removed timeline event
     * for each change. Used by the update paths; plain sync() stays for creation.
     *
     * @param  array<int, int>  $ids
     */
    public function syncLabelsWithActivity(array $ids): void
    {
        $before = Cast::ints($this->labels()->pluck('labels.id')->all());
        $this->labels()->sync($ids);
        $after = Cast::ints($this->labels()->pluck('labels.id')->all());

        $added = array_diff($after, $before);
        $removed = array_diff($before, $after);

        if ($added === [] && $removed === []) {
            return;
        }

        $names = Label::query()
            ->whereIn('id', array_merge($added, $removed))
            ->pluck('name', 'id');

        foreach ($added as $id) {
            $this->recordActivity('label_added', ['name' => $names[$id] ?? null]);
        }

        foreach ($removed as $id) {
            $this->recordActivity('label_removed', ['name' => $names[$id] ?? null]);
        }
    }

    /**
     * Where this issue came from, when another app filed it. The source-to-URL
     * mapping is configuration (config/issue_sources.php), so a new filer needs
     * a config entry rather than a code change. An unmapped source still
     * renders, just without a link.
     *
     * @return array{source: string, label: string, reference: string|null, url: string|null}|null
     */
    public function originatingReport(): ?array
    {
        if ($this->source === null) {
            return null;
        }

        /** @var array{label?: string, url?: string}|null $config */
        $config = config("issue_sources.{$this->source}");

        $url = $config['url'] ?? null;

        return [
            'source' => $this->source,
            'label' => $config['label'] ?? Str::headline($this->source),
            'reference' => $this->external_ref,
            'url' => $url !== null && $this->external_ref !== null
                ? str_replace(':ref', rawurlencode($this->external_ref), $url)
                : null,
        ];
    }

    /**
     * People following this issue. The pivot's `watching` flag distinguishes
     * "never subscribed" from "deliberately left", which auto-watch has to
     * respect.
     *
     * @return BelongsToMany<User, $this>
     */
    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'issue_watchers')
            ->withPivot('watching')
            ->withTimestamps();
    }

    /**
     * Everyone who should hear about a change: active watchers plus the
     * assignee, who is notified whether or not they ever pressed watch.
     *
     * @return Collection<int, User>
     */
    public function notifiable(?User $except = null): Collection
    {
        $recipients = $this->watchers()->wherePivot('watching', true)->get();

        $assignee = $this->assignee;

        if ($assignee !== null && ! $recipients->contains('id', $assignee->id)) {
            $recipients->push($assignee);
        }

        return $recipients
            ->reject(fn (User $user): bool => $except !== null && $user->id === $except->id)
            ->unique('id')
            ->values();
    }

    /**
     * The ticket's pull requests, oldest first: one per repository it was built in.
     *
     * @return HasMany<PullRequest, $this>
     */
    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class)->orderBy('id');
    }

    /**
     * Links out of this issue. Both directions of a pair are stored, so this
     * alone answers "what does this relate to" without a union.
     *
     * @return HasMany<IssueLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(IssueLink::class);
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * @return HasMany<Attachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /**
     * @return HasMany<IssueDescriptionRevision, $this>
     */
    public function descriptionRevisions(): HasMany
    {
        return $this->hasMany(IssueDescriptionRevision::class);
    }

    /**
     * @return HasMany<IssueChatMessage, $this>
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(IssueChatMessage::class);
    }

    /**
     * @return HasMany<Commit, $this>
     */
    public function commits(): HasMany
    {
        return $this->hasMany(Commit::class);
    }

    /**
     * An epic is split into sub-issues, which are built one by one: it is
     * never checked for readiness and Claude never builds it itself.
     */
    public function isEpic(): bool
    {
        return $this->children()->exists();
    }

    /**
     * The repositories Claude builds this ticket in, in order: what the last
     * readiness check named among the project's, else the project's default.
     *
     * @return list<string>
     */
    public function agentRepositoryPlan(): array
    {
        $allowed = $this->project->agentRepositories();
        $plan = array_values(array_filter(
            $this->readiness['repositories'] ?? [],
            fn (string $repository): bool => in_array($repository, $allowed, true),
        ));

        if ($plan !== []) {
            return $plan;
        }

        $default = $this->project->agentRepository();

        return $default === null ? [] : [$default];
    }

    /**
     * Where Claude goes on with this ticket: the first repository of the plan
     * whose pull request for it is not merged yet. Null when all are.
     */
    public function nextAgentRepository(): ?string
    {
        $merged = $this->mergedRepositories();

        foreach ($this->agentRepositoryPlan() as $repository) {
            if (! in_array(strtolower($repository), $merged, true)) {
                return $repository;
            }
        }

        return null;
    }

    /**
     * The repositories (owner/name, lower case) a pull request for this ticket was merged in.
     *
     * @return list<string>
     */
    public function mergedRepositories(): array
    {
        $merged = [];

        foreach ($this->activities()->where('type', 'pr_merged')->pluck('data') as $data) {
            $data = is_array($data) ? $data : [];
            // Merges recorded before the repository was kept name it only in the link.
            $repository = is_string($data['repository'] ?? null) ? $data['repository']
                : (preg_match('#^https://github\.com/([^/]+/[^/]+)/pull/#', Cast::string($data['url'] ?? null), $match) === 1 ? $match[1] : '');
            $repository = strtolower($repository);

            if ($repository !== '' && ! in_array($repository, $merged, true)) {
                $merged[] = $repository;
            }
        }

        return $merged;
    }

    /**
     * Whether the last readiness check read something that has since changed:
     * the ticket itself, or the status of a ticket it links to or names.
     * Checks from before related tickets were read only compare the ticket.
     */
    public function readinessOutdated(): bool
    {
        $readiness = $this->readiness;

        if ($readiness === null) {
            return false;
        }

        if ($readiness['fingerprint'] !== $this->readinessFingerprint()) {
            return true;
        }

        return isset($readiness['related']) && $readiness['related'] !== RelatedTickets::fingerprint($this);
    }

    /**
     * Whether checking again would read exactly what the last check read. A
     * check from before related tickets were read is never current, so one
     * queued because a related ticket moved still runs.
     */
    public function readinessCurrent(): bool
    {
        $readiness = $this->readiness;

        return $readiness !== null
            && isset($readiness['related'])
            && ! $this->readinessOutdated();
    }

    public function readinessFingerprint(): string
    {
        $read = [
            $this->title,
            $this->description,
            $this->comments()->orderBy('id')->pluck('body')->all(),
            // Queried, not the relation: callers often have the issue without its project.
            Project::query()->whereKey($this->project_id)->value('claude_context'),
        ];

        // Only when there is one, so checks from before the technical part stay current.
        if (($this->technical ?? '') !== '') {
            $read[] = $this->technical;
        }

        return sha1((string) json_encode($read));
    }

    /**
     * Record a timeline event against this issue, attributed to the current user.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordActivity(string $type, array $data = [], ?int $userId = null): void
    {
        $this->activities()->create([
            'user_id' => $userId ?? auth()->id(),
            'type' => $type,
            'data' => $data === [] ? null : $data,
        ]);
    }

    /**
     * Record a timeline event that folds repeated edits by the same user within
     * a short window into a single entry. The detail page autosaves free-text
     * fields on a debounce, so title/description edits would otherwise flood the
     * timeline with one row per save.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordActivityCollapsing(string $type, array $data = [], int $windowMinutes = 10): void
    {
        $recent = $this->activities()
            ->where('type', $type)
            ->where('user_id', auth()->id())
            ->where('created_at', '>=', now()->subMinutes($windowMinutes))
            ->latest('created_at')
            ->first();

        if ($recent !== null) {
            $recent->forceFill([
                'data' => $data === [] ? null : $data,
                'created_at' => now(),
            ])->save();

            return;
        }

        $this->recordActivity($type, $data);
    }

    public function getRouteKeyName(): string
    {
        return 'identifier';
    }

    /**
     * The watcher count and whether the user watches, loaded with the query as
     * `watcher_count` and `watching`. Asking each issue for them on its own cost
     * two queries per card on the board.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeWithWatchers(Builder $query, User $user): Builder
    {
        return $query
            ->withCount(['watchers as watcher_count' => fn (Builder $watchers) => self::activeWatchers($watchers)])
            ->withExists(['watchers as watching' => fn (Builder $watchers) => self::activeWatchers($watchers)->where('users.id', $user->id)]);
    }

    /**
     * The same as withWatchers(), for an issue that is already loaded.
     */
    public function loadWatchers(User $user): self
    {
        return $this
            ->loadCount(['watchers as watcher_count' => fn (Builder $watchers) => self::activeWatchers($watchers)])
            ->loadExists(['watchers as watching' => fn (Builder $watchers) => self::activeWatchers($watchers)->where('users.id', $user->id)]);
    }

    /**
     * @param  Builder<User>  $watchers
     * @return Builder<User>
     */
    private static function activeWatchers(Builder $watchers): Builder
    {
        return $watchers->where('issue_watchers.watching', true);
    }

    /**
     * The board's order: position first, then the newest, so lanes that were
     * never reordered show the latest ticket on top. Auto-start reads the
     * backlog in this order too.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeInBoardOrder(Builder $query): Builder
    {
        return $query->orderBy('board_position')->latest()->orderByDesc('issues.id');
    }

    /**
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /**
     * Drop issues whose project is archived.
     *
     * Archiving a project is how a body of work is put away, so its issues should
     * stop counting as open the moment it happens. Without this, archiving cleared
     * the project list and left every number exactly where it was (TRACK-236).
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeInActiveProject(Builder $query): Builder
    {
        return $query->whereHas('project', fn (Builder $project) => $project->whereNull('archived_at'));
    }

    /**
     * Limit to issues in projects the given user is a member of.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        // Grouped so the OR does not leak into sibling conditions on the query.
        return $query->where(function (Builder $query) use ($user): void {
            $query
                // Unrestricted direct member: every issue in the project.
                ->whereHas('project.members', fn (Builder $members) => $members
                    ->whereKey($user->id)
                    ->where('project_user.own_issues_only', false))
                // Restricted direct member: only issues they report or are assigned.
                ->orWhere(function (Builder $query) use ($user): void {
                    $query
                        ->whereHas('project.members', fn (Builder $members) => $members
                            ->whereKey($user->id)
                            ->where('project_user.own_issues_only', true))
                        ->where(fn (Builder $own) => $own
                            ->where('issues.owner_id', $user->id)
                            ->orWhere('issues.assignee_id', $user->id));
                })
                // Owner/admin of the project's organization: implied admin, unrestricted.
                ->orWhereHas('project.organization.members', fn (Builder $members) => $members
                    ->whereKey($user->id)
                    ->whereIn('organization_user.role', [OrganizationRole::Owner->value, OrganizationRole::Admin->value]));
        });
    }

    /**
     * Narrow a listing to the organization being viewed.
     *
     * @param  Builder<Issue>  $query
     * @return Builder<Issue>
     */
    public function scopeInOrganization(Builder $query, ?Organization $organization): Builder
    {
        return $organization === null
            ? $query
            : $query->whereHas('project', fn (Builder $project) => $project->where('organization_id', $organization->id));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => IssueType::class,
            'priority' => IssuePriority::class,
            'status' => IssueStatus::class,
            'closed_at' => 'datetime',
            'archived_at' => 'datetime',
            'azure_rev' => 'integer',
            'azure_synced' => 'array',
            'readiness' => 'array',
        ];
    }
}
