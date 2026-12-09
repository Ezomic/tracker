<?php

declare(strict_types=1);

namespace App\Services\AgentContext;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Never reported: the error reporter would send the request along, and the
 * ticket text is only meant for Claude.
 */
class AgentContextDraftFailed extends RuntimeException implements ShouldntReport {}
