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

    /** A run may take minutes, which login code and invitation mail cannot wait for. */
    public const string QUEUE = 'docs';

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = SyncProjectDocsAction::LOCK_SECONDS;

    /** The commit the notes were at when the run was asked for. */
    public readonly ?string $startingHead;

    public function __construct(public readonly Project $project)
    {
        $this->startingHead = $project->docsSync()->first()?->head_sha;
        $this->onQueue(self::QUEUE);
    }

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
            $sync->head_sha = $this->startingHead;
            app(RecordDocsSyncFailureAction::class)->handle($sync, DocsSyncError::Unexpected);
        }
    }
}
