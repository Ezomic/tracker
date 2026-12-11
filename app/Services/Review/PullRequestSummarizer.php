<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Support\ClaudeUsageTag;
use Illuminate\Container\Attributes\Bind;

#[Bind(ClaudePullRequestSummarizer::class)]
interface PullRequestSummarizer
{
    /**
     * What a pull request changes, in plain words for the product owner, in
     * the ticket's language.
     *
     * @throws PullRequestSummaryFailed
     */
    public function summarize(string $ticket, string $pullRequest, ClaudeUsageTag $tag): string;
}
