<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;

/**
 * What a Claude call was for, so its cost lands on the right project and
 * feature.
 */
final readonly class ClaudeUsageTag
{
    public const string DRAFTING = 'drafting';

    public const string READINESS = 'readiness';

    public const string IMPROVE = 'improve';

    public const string NOTES = 'notes';

    public const string AGENT_CONTEXT = 'agent_context';

    public const string CHAT = 'chat';

    public const string REVIEW = 'review';

    public function __construct(
        public string $feature,
        public ?int $projectId,
        public ?int $organizationId,
    ) {}

    public static function for(string $feature, Project $project): self
    {
        return new self($feature, $project->id, $project->organization_id);
    }
}
