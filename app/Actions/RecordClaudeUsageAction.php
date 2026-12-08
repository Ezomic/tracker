<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ClaudeUsage;
use App\Support\ClaudePricing;
use App\Support\ClaudeUsageTag;

class RecordClaudeUsageAction
{
    /**
     * Store a call as soon as Claude answered: a refused or cut-off answer is
     * billed too.
     */
    public function handle(ClaudeUsageTag $tag, string $model, int $inputTokens, int $outputTokens): void
    {
        ClaudeUsage::query()->create([
            'organization_id' => $tag->organizationId,
            'project_id' => $tag->projectId,
            'feature' => $tag->feature,
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cost_nanos' => ClaudePricing::costNanos($model, $inputTokens, $outputTokens),
        ]);
    }
}
