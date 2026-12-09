<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Services\AzureDevOps\AzureBoardsClient;
use App\Services\AzureDevOps\AzureSyncFailed;
use App\Services\AzureDevOps\AzureWorkItem;
use App\Support\Cast;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Bring a project's issues up to date with its Azure boards. When the project
 * sends its changes too, tracker changes Azure has not seen yet go out first,
 * which also retries pushes that failed.
 */
class PullAzureBoardsAction
{
    /** Longer than any run may take, so a lock outlives its run only if the process died. */
    public const int LOCK_SECONDS = 600;

    public const string DELETED = 'Deleted in Azure Boards';

    public const string OFF_BOARD = 'No longer on a synced Azure board';

    private const int OVERLAP_MINUTES = 5;

    /** Children are linked before their parents, so a middle level keeps its children. */
    private const array LINK_ORDER = ['Task' => 0, 'Issue' => 1, 'Epic' => 3];

    public function __construct(
        private readonly ApplyAzureWorkItemAction $apply,
        private readonly ArchiveIssueAction $archive,
        private readonly PushIssueToAzureAction $push,
        private readonly RecordAzureSyncFailureAction $failure,
    ) {}

    public static function lockName(int $projectId): string
    {
        return "azure-sync:{$projectId}";
    }

    /**
     * Null when nothing was recorded: sync off or missing, or another run in
     * progress.
     */
    public function handle(Project $project): ?AzureSync
    {
        $lock = Cache::lock(self::lockName($project->id), self::LOCK_SECONDS);

        if ($lock->get() === false) {
            return null;
        }

        try {
            return $this->run($project);
        } finally {
            $lock->release();
        }
    }

    private function run(Project $project): ?AzureSync
    {
        $sync = AzureSync::query()->with('project')->where('project_id', $project->id)->first();

        if ($sync === null || ! $sync->enabled) {
            return null;
        }

        try {
            return NotifyIssueWebhooksAction::batch(fn (): AzureSync => PushIssueToAzureAction::withoutPushing(
                fn (): AzureSync => $this->pull($sync, AzureBoardsClient::for($sync)),
            ));
        } catch (AzureSyncFailed $failed) {
            return $this->failure->handle($sync, $failed->error);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure->handle($sync, AzureSyncError::Unexpected);
        }
    }

    private function pull(AzureSync $sync, AzureBoardsClient $client): AzureSync
    {
        $teams = $sync->teamsByArea();
        $areas = array_keys($teams);

        // No board ticked yet (the first save only stores the token): every
        // synced issue would look gone.
        if ($areas === []) {
            return $this->succeeded($sync, ['imported_count' => 0, 'updated_count' => 0, 'archived_count' => 0], $sync->watermark);
        }

        if ($sync->push_enabled) {
            foreach ($this->push->pending($sync) as $issue) {
                $this->push->push($sync, $client, $issue);
            }
        }

        // From before the first query, so an item changed while this run reads
        // is picked up next time. The margin covers clock skew with Azure; the
        // revision check makes the overlap cheap.
        $watermark = CarbonImmutable::now()->subMinutes(self::OVERLAP_MINUTES);
        $onBoards = $client->idsInAreas($areas);
        $synced = $this->syncedIssues($sync->project);

        $changed = $sync->watermark === null ? $onBoards : $client->idsInAreas($areas, $sync->watermark);
        $gone = $synced->filter(fn (Issue $issue): bool => $issue->archived_at === null && ! in_array((int) $issue->external_ref, $onBoards, true));
        $returning = $synced->filter(fn (Issue $issue): bool => $this->archivedBySync($issue) && in_array((int) $issue->external_ref, $onBoards, true));
        $unknown = array_diff($onBoards, array_map(intval(...), $synced->keys()->all()));

        $items = $client->workItems([
            ...$changed,
            ...$unknown,
            ...$returning->map(fn (Issue $issue): int => (int) $issue->external_ref)->values()->all(),
            ...$gone->map(fn (Issue $issue): int => (int) $issue->external_ref)->values()->all(),
        ]);

        $counts = ['imported_count' => 0, 'updated_count' => 0, 'archived_count' => 0];

        foreach ($gone as $issue) {
            $item = $items[(int) $issue->external_ref] ?? null;

            if ($item === null || ! isset($teams[$item->area])) {
                $this->archive->handle($issue, $item === null ? self::DELETED : self::OFF_BOARD);
                $counts['archived_count']++;
            }
        }

        $applied = [];

        foreach ($items as $item) {
            if (! isset($teams[$item->area])) {
                continue;
            }

            $issue = $synced->get((string) $item->id);

            if ($issue !== null && $this->archivedBySync($issue)) {
                $this->archive->unarchive($issue);
                $counts['updated_count']++;
            } elseif ($issue !== null && $issue->azure_rev === $item->rev && $issue->azure_board === $teams[$item->area]) {
                continue;
            } else {
                $counts[$issue === null ? 'imported_count' : 'updated_count']++;
            }

            $applied[$item->id] = $this->apply->handle($sync->project, $item, $teams[$item->area], $issue);
        }

        $this->linkParents($sync->project, array_intersect_key($items, $applied));

        return $this->succeeded($sync, $counts, $watermark);
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function succeeded(AzureSync $sync, array $counts, ?CarbonInterface $watermark): AzureSync
    {
        $sync->update($counts + [
            'status' => AzureSyncStatus::Succeeded,
            'error' => null,
            'failure_count' => 0,
            'watermark' => $watermark,
            'requested_at' => null,
            'finished_at' => now(),
            'succeeded_at' => now(),
        ]);

        return $sync;
    }

    /**
     * Synced issues keyed by work item id, archived ones included.
     *
     * @return Collection<string, Issue>
     */
    private function syncedIssues(Project $project): Collection
    {
        return Issue::query()
            ->where('project_id', $project->id)
            ->where('source', AzureSync::SOURCE)
            ->get()
            ->keyBy(fn (Issue $issue): string => (string) $issue->external_ref);
    }

    private function archivedBySync(Issue $issue): bool
    {
        return $issue->archived_at !== null && in_array($issue->archive_reason, [self::DELETED, self::OFF_BOARD], true);
    }

    /**
     * The tracker nests one level: an issue with children gets no parent, and
     * a parent that has a parent of its own is not used.
     *
     * @param  array<int, AzureWorkItem>  $items
     */
    private function linkParents(Project $project, array $items): void
    {
        uasort($items, fn (AzureWorkItem $a, AzureWorkItem $b): int => (self::LINK_ORDER[$a->type] ?? 2) <=> (self::LINK_ORDER[$b->type] ?? 2));

        $synced = $this->syncedIssues($project);
        $byId = $synced->keyBy('id');
        $parentIds = Issue::query()->where('project_id', $project->id)->whereNotNull('parent_id')->pluck('parent_id')->all();
        $hasChildren = array_fill_keys(Cast::ints($parentIds), true);

        foreach ($items as $item) {
            $issue = $synced->get((string) $item->id);
            $parent = $item->parentId === null ? null : $synced->get((string) $item->parentId);

            if ($issue === null) {
                continue;
            }

            if ($parent !== null && ! ApplyAzureWorkItemAction::nests($parent, isset($hasChildren[$issue->id]))) {
                $parent = null;
            }

            $current = $issue->parent_id === null ? null : ($byId->get($issue->parent_id) ?? Issue::query()->find($issue->parent_id));
            $this->apply->linkParent($issue, $item, $parent, $current);

            if ($issue->parent_id !== null) {
                $hasChildren[$issue->parent_id] = true;
            }
        }
    }
}
