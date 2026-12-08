<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\CheckIssueReadinessAction;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Services\Integrations;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ReadinessBudget;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Check one ticket with Claude once it has been left alone for a while: every
 * edit pushes the moment back, so a burst of typing costs one check.
 */
class CheckIssueReadinessJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int QUIET_SECONDS = 300;

    /** Waiting for the ticket to settle is no failure. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $uniqueFor = 86400;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Issue $issue, int $delaySeconds = self::QUIET_SECONDS)
    {
        $this->onQueue(SyncProjectDocsJob::QUEUE);
        $this->delay($delaySeconds);
        $this->afterCommit();
    }

    /**
     * Note an edit, so a check already waiting holds off until the ticket is quiet.
     */
    public static function touched(Issue $issue): void
    {
        Cache::put(self::quietKey($issue), now()->addSeconds(self::QUIET_SECONDS)->getTimestamp(), self::QUIET_SECONDS);
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function uniqueId(): string
    {
        return (string) $this->issue->id;
    }

    public function handle(CheckIssueReadinessAction $action, Integrations $integrations): void
    {
        $issue = $this->issue->fresh(['project.organization']);

        if ($issue === null || ! $this->wanted($issue, $integrations)) {
            return;
        }

        $quietAt = Cache::get(self::quietKey($issue));

        if (is_int($quietAt) && $quietAt > now()->getTimestamp()) {
            $this->release($quietAt - now()->getTimestamp());

            return;
        }

        if ($issue->readiness !== null && $issue->readiness['fingerprint'] === $issue->readinessFingerprint()) {
            return;
        }

        if (! ReadinessBudget::take($issue->project)) {
            return;
        }

        try {
            $action->handle($issue, null);
        } catch (ReadinessCheckFailed) {
            // Logged by the checker; the next edit tries again.
        }
    }

    private function wanted(Issue $issue, Integrations $integrations): bool
    {
        return $issue->project->readiness_auto
            && $issue->archived_at === null
            && $issue->status !== IssueStatus::Done
            && $integrations->readinessCheck($issue->project->organization);
    }

    private static function quietKey(Issue $issue): string
    {
        return "readiness-quiet:{$issue->id}";
    }
}
