<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkflowState;
use App\Services\AzureDevOps\AzureFields;
use App\Services\AzureDevOps\AzureWorkItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bring one issue up to date with its work item. Only the fields Azure changed
 * since the last sync are taken over, so a tracker edit Azure did not touch
 * survives. A field both sides changed keeps Azure's value, as a conflict.
 *
 * @phpstan-import-type Snapshot from AzureFields
 */
class ApplyAzureWorkItemAction
{
    public function __construct(
        private readonly CreateIssueAction $create,
        private readonly ResolveWorkflowStateAction $resolve,
        private readonly MoveIssueToStateAction $move,
        private readonly SetIssueParentAction $parent,
        private readonly RecordAzureConflictAction $conflict,
    ) {}

    /**
     * Its parent is linked separately, once every item of the run exists.
     */
    public function handle(Project $project, AzureWorkItem $item, string $board, ?Issue $issue): Issue
    {
        return PushIssueToAzureAction::withoutPushing(fn (): Issue => DB::transaction(function () use ($project, $item, $board, $issue): Issue {
            $azure = AzureFields::azure($item, $board);
            $snapshot = $issue?->azure_synced;

            $issue ??= $this->create->handle(
                project: $project,
                title: $item->title,
                type: IssueType::Feature,
                description: $azure['description'],
                assignee: $this->member($project, $item->assignedToLogin),
                source: AzureSync::SOURCE,
                externalRef: (string) $item->id,
                assigneeName: $item->assignedTo,
                reporterName: $item->createdBy,
            );

            $changed = $this->changedInAzure($issue, $item, $board, $snapshot);
            $takes = fn (string $field): bool => in_array($field, $changed, true);

            $issue->forceFill([
                'title' => $takes('title') ? $item->title : $issue->title,
                'description' => $takes('description') ? $azure['description'] : $issue->description,
                'azure_board' => $takes('board') ? $board : $issue->azure_board,
                'azure_rev' => $item->rev,
                'azure_synced' => AzureFields::snapshot(
                    $item,
                    $board,
                    $snapshot === null || $takes('description') ? $azure['description'] : $snapshot['description'],
                    $snapshot['parent'] ?? null,
                ),
            ])->save();

            if ($takes('state')) {
                $this->moveTo($issue, $item->state);
            }

            return $issue;
        }));
    }

    /**
     * Link the issue to the parent Azure gives it, when Azure changed the
     * parent since the last sync. $parent is null when Azure has none, or when
     * the tracker's single level of nesting leaves it out.
     */
    public function linkParent(Issue $issue, AzureWorkItem $item, ?Issue $parent, ?Issue $current): void
    {
        $snapshot = $issue->azure_synced;
        $known = $snapshot['parent'] ?? null;

        if ($snapshot !== null && $item->parentId === $known) {
            return;
        }

        $linked = $parent === null ? null : (int) $parent->external_ref;
        $tracker = AzureFields::tracker($issue, $current)['parent'];

        PushIssueToAzureAction::withoutPushing(function () use ($issue, $parent, $current, $snapshot, $known, $linked, $tracker): void {
            if ($snapshot !== null && $tracker !== $known && $tracker !== $linked) {
                $this->conflict->handle($issue, 'parent', $parent?->identifier, $current?->identifier);
            }

            if ($issue->parent_id !== $parent?->id) {
                // The activity log names the parent; set it so it is not lazy loaded.
                $issue->setRelation('parent', $parent);
                $this->parent->handle($issue, $parent);
            }

            if ($snapshot !== null) {
                $issue->forceFill(['azure_synced' => ['parent' => $linked] + $snapshot])->save();
            }
        });
    }

    /**
     * The member the work item is assigned to, matched on their sign-in. Who
     * is not a member here keeps their Azure name instead.
     */
    private function member(Project $project, ?string $login): ?User
    {
        if ($login === null) {
            return null;
        }

        $user = User::query()->where('email', Str::lower($login))->first();

        return $user !== null && $project->hasMember($user) ? $user : null;
    }

    /** The tracker nests one level: a parent with a parent of its own, or a child with children, is left out. */
    public static function nests(Issue $parent, bool $childHasChildren): bool
    {
        return $parent->parent_id === null && ! $childHasChildren;
    }

    /**
     * @param  Snapshot|null  $snapshot
     * @return list<string>
     */
    private function changedInAzure(Issue $issue, AzureWorkItem $item, string $board, ?array $snapshot): array
    {
        if ($snapshot === null) {
            return AzureFields::COMPARED;
        }

        $azure = AzureFields::azure($item, $board);
        $tracker = AzureFields::tracker($issue, null);
        $changed = [];

        foreach (AzureFields::COMPARED as $field) {
            if (! AzureFields::azureChanged($field, $item, $board, $snapshot)) {
                continue;
            }

            if ($tracker[$field] !== $snapshot[$field] && $tracker[$field] !== $azure[$field]) {
                $this->conflict->handle($issue, $field, $azure[$field], $tracker[$field]);
            }

            $changed[] = $field;
        }

        return $changed;
    }

    /**
     * Doing covers both in progress and in review, so an issue in review stays
     * there while Azure says Doing.
     */
    private function moveTo(Issue $issue, string $state): void
    {
        $status = match ($state) {
            'To Do' => IssueStatus::Backlog,
            'Doing' => IssueStatus::InProgress,
            'Done' => IssueStatus::Done,
            default => null,
        };

        if ($status === null
            || $status === $issue->status
            || ($status === IssueStatus::InProgress && $issue->status === IssueStatus::InReview)) {
            return;
        }

        $lane = $this->resolve->handle($issue->project, $status);

        if ($lane instanceof WorkflowState) {
            $this->move->handle($issue, $lane);

            return;
        }

        $issue->forceFill([
            'status' => $status,
            'closed_at' => $status === IssueStatus::Done ? now() : null,
        ])->save();
    }
}
