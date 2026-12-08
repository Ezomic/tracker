<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\PullAzureBoardsAction;
use App\Actions\PushIssueToAzureAction;
use App\Actions\RecordAzureSyncFailureAction;
use App\Enums\AzureSyncError;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Services\AzureDevOps\AzureSyncFailed;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Send one issue's changes to Azure Boards shortly after it changed. Changes
 * made while this waits are sent along, since the push reads the issue fresh.
 */
class PushIssueToAzureJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int DELAY_SECONDS = 5;

    /** How long to wait for a sync run that holds the project's lock. */
    private const int BUSY_SECONDS = 30;

    /** Waiting for a sync run's lock is no failure; only errors count towards giving up. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $uniqueFor = PullAzureBoardsAction::LOCK_SECONDS;

    public function __construct(public Issue $issue)
    {
        $this->onQueue(SyncProjectDocsJob::QUEUE);
        $this->delay(self::DELAY_SECONDS);
        $this->afterCommit();
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function uniqueId(): string
    {
        return (string) $this->issue->id;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(PushIssueToAzureAction $push): void
    {
        if (! $push->handle($this->issue)) {
            $this->release(self::BUSY_SECONDS);
        }
    }

    /** The scheduled run retries it every five minutes from here on. */
    public function failed(?Throwable $exception): void
    {
        $sync = AzureSync::pushingFor($this->issue->project_id);

        if ($sync !== null) {
            app(RecordAzureSyncFailureAction::class)->handle(
                $sync,
                $exception instanceof AzureSyncFailed ? $exception->error : AzureSyncError::Unexpected,
            );
        }
    }
}
