<?php

declare(strict_types=1);

namespace App\Services\AzureDevOps;

use Carbon\CarbonImmutable;

final readonly class AzureWorkItem
{
    public function __construct(
        public int $id,
        public int $rev,
        public string $type,
        public string $title,
        public string $state,
        public string $area,
        public ?string $description,
        public ?int $parentId,
        public CarbonImmutable $changedAt,
        /** Position of the parent link in the item's relations, for removing it. */
        public ?int $parentRelation = null,
    ) {}
}
