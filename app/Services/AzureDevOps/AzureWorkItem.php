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
        /** Display name of whoever it is assigned to, a person who may have no account here. */
        public ?string $assignedTo = null,
        /** Their sign-in, usually an email address, to match a member by. */
        public ?string $assignedToLogin = null,
        /** Display name of whoever created it in Azure. */
        public ?string $createdBy = null,
    ) {}
}
