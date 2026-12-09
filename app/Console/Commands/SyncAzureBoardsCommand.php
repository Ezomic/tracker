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
            $before = $project->azureSync?->needsAttention() ?? false;
            $sync = $action->handle($project);
            $this->line("{$project->key}: {$this->summary($sync)}");
            // A failed command mails the admin, and it runs every five minutes: fail it
            // only when a failure first needs attention, not on every run after.
            $failed = $failed || (($sync?->needsAttention() ?? false) && ! $before);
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
