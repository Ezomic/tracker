<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\FinishAgentRunAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Handles the end of a Claude run off the webhook request: reading the run's
 * notes from GitHub can take longer than GitHub waits for an answer.
 */
class FinishAgentRunJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public string $repository,
        public int $runId,
        public string $conclusion,
        public string $url,
    ) {}

    public function handle(FinishAgentRunAction $finish): void
    {
        $finish->handle($this->repository, $this->runId, $this->conclusion, $this->url);
    }
}
