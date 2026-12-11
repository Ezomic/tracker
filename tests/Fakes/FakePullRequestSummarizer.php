<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Services\Review\PullRequestSummarizer;
use App\Services\Review\PullRequestSummaryFailed;
use App\Support\ClaudeUsageTag;

final class FakePullRequestSummarizer implements PullRequestSummarizer
{
    /** @var list<array{ticket: string, pullRequest: string}> */
    public array $calls = [];

    public function __construct(private readonly string|PullRequestSummaryFailed $result = 'It adds an export button.') {}

    public function summarize(string $ticket, string $pullRequest, ClaudeUsageTag $tag): string
    {
        $this->calls[] = ['ticket' => $ticket, 'pullRequest' => $pullRequest];

        if ($this->result instanceof PullRequestSummaryFailed) {
            throw $this->result;
        }

        return $this->result;
    }
}
