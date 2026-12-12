<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Services\AzureDevOps\AzureBoardsClient;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Turns the Azure Tasks of chosen issues into Issues, so the board shows them
 * as cards. Earlier versions filed every new tracker issue as a Task, which
 * the board only shows under an Issue. Only a Task without children in the
 * tracker and without an Issue above it in Azure is changed; anything else is
 * reported and left alone. Nothing is ever deleted.
 */
class ConvertAzureTasksToIssuesAction
{
    /**
     * @param  list<string>  $identifiers
     * @return list<array{issue: string, result: string}>
     */
    public function handle(Project $project, array $identifiers, bool $apply): array
    {
        $sync = AzureSync::pushingFor($project->id) ?? throw new RuntimeException("Pushing to Azure is not on for {$project->key}.");
        $lock = Cache::lock(PullAzureBoardsAction::lockName($project->id), PullAzureBoardsAction::LOCK_SECONDS);

        if ($lock->get() === false) {
            throw new RuntimeException('A sync run holds the lock; try again in a minute.');
        }

        try {
            $client = AzureBoardsClient::for($sync);

            return array_map(fn (string $identifier): array => [
                'issue' => $identifier,
                'result' => $this->convert($client, $project, $identifier, $apply),
            ], $identifiers);
        } finally {
            $lock->release();
        }
    }

    private function convert(AzureBoardsClient $client, Project $project, string $identifier, bool $apply): string
    {
        $issue = Issue::query()
            ->where('project_id', $project->id)
            ->where('identifier', $identifier)
            ->where('source', AzureSync::SOURCE)
            ->whereNotNull('external_ref')
            ->first();

        if ($issue === null) {
            return 'skipped: not a synced issue of this project';
        }

        if ($issue->children()->exists()) {
            return 'skipped: has children';
        }

        $item = $client->workItem((int) $issue->external_ref);

        if ($item === null) {
            return 'skipped: not found in Azure';
        }

        if ($item->type !== 'Task') {
            return "skipped: already a {$item->type}";
        }

        if ($item->parentId !== null && $client->workItem($item->parentId)?->type === 'Issue') {
            return 'skipped: a Task under an Issue, which the board shows';
        }

        if (! $apply) {
            return "would change AB#{$item->id} from Task to Issue";
        }

        $updated = $client->update($item->id, $item->rev, [
            ['op' => 'add', 'path' => '/fields/System.WorkItemType', 'value' => 'Issue'],
            ['op' => 'add', 'path' => '/fields/System.State', 'value' => $item->state],
        ]);

        // Only the type changed, so an issue that was up to date still is.
        if ($issue->azure_rev === $item->rev) {
            PushIssueToAzureAction::withoutPushing(fn () => $issue->forceFill(['azure_rev' => $updated->rev])->save());
        }

        return "changed AB#{$item->id} from Task to Issue";
    }
}
