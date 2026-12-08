<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\PullAzureBoardsAction;
use App\Actions\RecordAzureSyncFailureAction;
use App\Enums\AzureSyncError;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The "Sync now" button. On the docs queue, which already has its own worker,
 * so a large first import never holds up login mail.
 */
class SyncAzureBoardsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = PullAzureBoardsAction::LOCK_SECONDS;

    public function __construct(public readonly Project $project)
    {
        $this->onQueue(SyncProjectDocsJob::QUEUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->project->id;
    }

    public function handle(PullAzureBoardsAction $action): void
    {
        $action->handle($this->project);
    }

    public function failed(): void
    {
        $sync = $this->project->azureSync()->first();

        if ($sync !== null) {
            app(RecordAzureSyncFailureAction::class)->handle($sync, AzureSyncError::Unexpected);
        }
    }
}
