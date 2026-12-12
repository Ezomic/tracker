<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AzureSyncError;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Services\AzureDevOps\AzureBoardsClient;
use App\Services\AzureDevOps\AzureFields;
use App\Services\AzureDevOps\AzureSyncFailed;
use App\Services\AzureDevOps\AzureWorkItem;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Send an issue's tracker changes to its Azure work item, creating the item
 * for a new issue. The item is read first: anything Azure changed is applied
 * here before writing, and a field both sides changed keeps Azure's value.
 * Nothing in Azure is ever deleted.
 */
class PushIssueToAzureAction
{
    /** Nested runs that apply Azure's values, during which changes are not sent back. */
    private static int $paused = 0;

    public function __construct(
        private readonly ApplyAzureWorkItemAction $apply,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function withoutPushing(callable $work): mixed
    {
        self::$paused++;

        try {
            return $work();
        } finally {
            self::$paused--;
        }
    }

    public static function paused(): bool
    {
        return self::$paused > 0;
    }

    /**
     * False when a sync run for the project holds the lock, so the caller can
     * try again later.
     */
    public function handle(Issue $issue): bool
    {
        $sync = AzureSync::pushingFor($issue->project_id);

        if ($sync === null) {
            return true;
        }

        $lock = Cache::lock(PullAzureBoardsAction::lockName($issue->project_id), PullAzureBoardsAction::LOCK_SECONDS);

        if ($lock->get() === false) {
            return false;
        }

        try {
            $fresh = $issue->fresh();

            if ($fresh !== null) {
                self::withoutPushing(fn () => $this->push($sync, AzureBoardsClient::for($sync), $fresh));
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    public function push(AzureSync $sync, AzureBoardsClient $client, Issue $issue): void
    {
        if ($issue->archived_at !== null || $sync->areaFor($issue->azure_board) === null) {
            return;
        }

        match ($issue->source) {
            null => $sync->push_status_only ? null : $this->create($sync, $client, $issue),
            AzureSync::SOURCE => $this->update($sync, $client, $issue),
            default => null,
        };
    }

    /**
     * The project's issues with tracker changes Azure has not seen yet.
     *
     * @return Collection<int, Issue>
     */
    public function pending(AzureSync $sync): Collection
    {
        return Issue::query()
            ->with('parent')
            ->where('project_id', $sync->project_id)
            ->whereNull('archived_at')
            ->whereNotNull('azure_board')
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', AzureSync::SOURCE))
            ->orderBy('id')
            ->get()
            ->filter(fn (Issue $issue): bool => $issue->source === null
                ? ! $sync->push_status_only
                : $this->changedInTracker($sync, $issue) !== [])
            ->values();
    }

    private function create(AzureSync $sync, AzureBoardsClient $client, Issue $issue): void
    {
        $parent = $this->parentRef($sync, $client, $issue);
        $operations = [
            ...$this->set('title', $issue, $sync),
            ...($issue->description === null ? [] : $this->set('description', $issue, $sync)),
            ...$this->set('state', $issue, $sync),
            ...$this->set('board', $issue, $sync),
            ...($parent === null ? [] : [['op' => 'add', 'path' => '/relations/-', 'value' => $client->parentLink($parent)]]),
        ];

        // A create whose answer got lost (a timeout, a failed save here) already made the
        // item; adopt it so a retry makes no duplicate. A create is all or nothing in Azure.
        $item = $this->createdEarlier($sync, $client, $issue)
            ?? $client->create($this->typeFor($client, $issue, $parent), $operations);

        $issue->forceFill([
            'source' => AzureSync::SOURCE,
            'external_ref' => (string) $item->id,
            'azure_rev' => $item->rev,
            'azure_synced' => AzureFields::snapshot($item, (string) $issue->azure_board, $issue->description, $parent),
        ])->save();

        $this->makeEpic($client, $sync, $parent);
    }

    private function update(AzureSync $sync, AzureBoardsClient $client, Issue $issue, bool $retried = false): void
    {
        if ($issue->azure_synced === null) {
            return;
        }

        $item = $client->workItem((int) $issue->external_ref);
        $board = $item === null ? null : ($sync->teamsByArea()[$item->area] ?? null);

        // Deleted, or moved off the synced boards: the pull archives it.
        if ($item === null || $board === null) {
            return;
        }

        if ($item->rev !== $issue->azure_rev) {
            $this->catchUp($sync, $issue, $item, $board);
        }

        $changed = $this->changedInTracker($sync, $issue);
        $previous = $issue->azure_synced;

        if ($changed === [] || $previous === null) {
            return;
        }

        $operations = [];
        $parent = null;
        // The parent the tracker shows, which nesting may leave unlinked even though Azure has one.
        $knownParent = $issue->azure_synced['parent'] ?? null;

        foreach ($changed as $field) {
            if ($field === 'parent') {
                $parent = $this->parentRef($sync, $client, $issue);
                $operations = [...$operations, ...$this->relink($client, $item, $parent)];
            } else {
                $operations = [...$operations, ...$this->set($field, $issue, $sync)];
            }
        }

        try {
            $updated = $client->update($item->id, $item->rev, $operations);
        } catch (AzureSyncFailed $failed) {
            if ($failed->error !== AzureSyncError::Changed || $retried) {
                throw $failed;
            }

            $this->update($sync, $client, $issue->refresh(), retried: true);

            return;
        }

        $snapshot = AzureFields::snapshot($updated, (string) $issue->azure_board, $issue->description, in_array('parent', $changed, true) ? $parent : $knownParent);

        $issue->forceFill([
            'azure_rev' => $updated->rev,
            // Only the state was sent, so the other fields keep their last synced
            // values: tracker edits to them stay pending instead of counting as sent.
            'azure_synced' => $sync->push_status_only
                ? [...$previous, 'state' => $snapshot['state']]
                : $snapshot,
        ])->save();

        $this->makeEpic($client, $sync, $parent);
    }

    /** An item this token made for the issue since it was filed, that no issue is linked to yet. */
    private function createdEarlier(AzureSync $sync, AzureBoardsClient $client, Issue $issue): ?AzureWorkItem
    {
        $ids = $client->idsCreatedByMe($issue->title, (string) $sync->areaFor($issue->azure_board), $issue->created_at ?? now());

        if ($ids === []) {
            return null;
        }

        $linked = Issue::query()
            ->where('project_id', $issue->project_id)
            ->where('source', AzureSync::SOURCE)
            ->whereIn('external_ref', array_map(strval(...), $ids))
            ->pluck('external_ref')
            ->all();
        $free = array_values(array_diff($ids, Cast::ints($linked)));

        return $free === [] ? null : $client->workItem($free[0]);
    }

    /** Take over what Azure changed since the last sync, so only tracker changes are left to send. */
    private function catchUp(AzureSync $sync, Issue $issue, AzureWorkItem $item, string $board): void
    {
        $this->apply->handle($sync->project, $item, $board, $issue);

        $parent = $item->parentId === null ? null : Issue::query()
            ->where('project_id', $issue->project_id)
            ->where('source', AzureSync::SOURCE)
            ->where('external_ref', (string) $item->parentId)
            ->first();

        if ($parent !== null && ! ApplyAzureWorkItemAction::nests($parent, $issue->children()->exists())) {
            $parent = null;
        }

        $this->apply->linkParent($issue, $item, $parent, $issue->parent);
        $issue->refresh();
    }

    /**
     * @return list<string>
     */
    private function changedInTracker(AzureSync $sync, Issue $issue): array
    {
        $snapshot = $issue->azure_synced;

        if ($snapshot === null) {
            return [];
        }

        $tracker = AzureFields::tracker($issue, $issue->parent);

        return array_values(array_filter(
            $sync->push_status_only ? ['state'] : [...AzureFields::COMPARED, 'parent'],
            fn (string $field): bool => $tracker[$field] !== $snapshot[$field],
        ));
    }

    /**
     * The Azure id of the issue's parent, creating the parent in Azure first
     * when it is a tracker issue that is not there yet.
     */
    private function parentRef(AzureSync $sync, AzureBoardsClient $client, Issue $issue): ?int
    {
        $parent = $issue->parent;
        $ref = AzureFields::parent($parent);

        if ($parent !== null && is_string($ref)) {
            $this->create($sync, $client, $parent);
            $ref = AzureFields::parent($parent);
        }

        return is_int($ref) ? $ref : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function relink(AzureBoardsClient $client, AzureWorkItem $item, ?int $parent): array
    {
        return [
            ...($item->parentRelation === null ? [] : [['op' => 'remove', 'path' => '/relations/'.$item->parentRelation]]),
            ...($parent === null ? [] : [['op' => 'add', 'path' => '/relations/-', 'value' => $client->parentLink($parent)]]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function set(string $field, Issue $issue, AzureSync $sync): array
    {
        [$path, $value] = match ($field) {
            'title' => ['System.Title', $issue->title],
            'description' => ['System.Description', AzureFields::html($issue->description)],
            'state' => ['System.State', AzureFields::state($issue->status)],
            default => ['System.AreaPath', $sync->areaFor($issue->azure_board)],
        };

        return [['op' => 'add', 'path' => "/fields/{$path}", 'value' => $value]];
    }

    /**
     * The type a new item gets, following the Basic process the boards use
     * (Epic, then Issue, then Task). The board shows Issues as cards and a
     * Task only under its Issue, so an item becomes a Task only below an Issue.
     */
    private function typeFor(AzureBoardsClient $client, Issue $issue, ?int $parent): string
    {
        if ($issue->children()->exists()) {
            return 'Epic';
        }

        $parentType = $parent === null ? null : $client->workItem($parent)?->type;

        return $parentType === 'Issue' ? 'Task' : 'Issue';
    }

    /** A Task that just became a parent turns into an Epic, as on the board. */
    private function makeEpic(AzureBoardsClient $client, AzureSync $sync, ?int $id): void
    {
        $item = $id === null ? null : $client->workItem($id);

        if ($item === null || $item->type !== 'Task') {
            return;
        }

        $updated = $client->update($item->id, $item->rev, [
            ['op' => 'add', 'path' => '/fields/System.WorkItemType', 'value' => 'Epic'],
            ['op' => 'add', 'path' => '/fields/System.State', 'value' => $item->state],
        ]);

        // Only the type changed, so an issue that was up to date still is.
        Issue::query()
            ->where('project_id', $sync->project_id)
            ->where('source', AzureSync::SOURCE)
            ->where('external_ref', (string) $id)
            ->where('azure_rev', $item->rev)
            ->first()
            ?->forceFill(['azure_rev' => $updated->rev])
            ->save();
    }
}
