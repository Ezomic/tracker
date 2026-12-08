<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\PullAzureBoardsAction;
use App\Enums\AzureSyncStatus;
use App\Models\AzureSync;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('azure:sync')]
#[Description('Bring synced projects up to date with their Azure boards')]
class SyncAzureBoardsCommand extends Command
{
    public function handle(PullAzureBoardsAction $action): int
    {
        $projects = Project::query()
            ->with('azureSync')
            ->whereNull('archived_at')
            ->whereHas('azureSync', fn (Builder $query) => $query->where('enabled', true))
            ->orderBy('key')
            ->get();

        $failed = false;

        foreach ($projects as $project) {
            $before = $project->azureSync?->status;
            $sync = $action->handle($project);
            $this->line("{$project->key}: {$this->summary($sync)}");
            // Only a new failure fails the command: it runs every five minutes, and each failure mails the admin.
            $failed = $failed || ($sync?->status === AzureSyncStatus::Failed && $before !== AzureSyncStatus::Failed);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function summary(?AzureSync $sync): string
    {
        if ($sync === null) {
            return 'skipped, another run or a settings change got there first.';
        }

        if ($sync->status === AzureSyncStatus::Failed) {
            return "failed. {$sync->error?->description()}";
        }

        return "{$sync->imported_count} imported, {$sync->updated_count} updated, {$sync->archived_count} archived.";
    }
}
