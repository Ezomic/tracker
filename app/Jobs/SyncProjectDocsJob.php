<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RecordDocsSyncFailureAction;
use App\Actions\SyncProjectDocsAction;
use App\Enums\DocsSyncError;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The "Sync now" button: a first import reads one file per request, too slow to
 * hold a page open for.
 */
class SyncProjectDocsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = SyncProjectDocsAction::LOCK_SECONDS;

    public function __construct(public readonly Project $project) {}

    public function uniqueId(): string
    {
        return (string) $this->project->id;
    }

    public function handle(SyncProjectDocsAction $action): void
    {
        $action->handle($this->project);
    }

    public function failed(): void
    {
        $sync = $this->project->docsSync()->first();

        if ($sync !== null) {
            app(RecordDocsSyncFailureAction::class)->handle($sync, DocsSyncError::Unexpected);
        }
    }
}
