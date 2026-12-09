<?php

declare(strict_types=1);

namespace App\Services\GitHub;

/**
 * A started workflow run: the link to show, and the run's id when GitHub gave
 * one, which the workflow_run webhook names when the run ends.
 */
final readonly class DispatchedRun
{
    public function __construct(
        public string $url,
        public ?int $id,
    ) {}
}
