<?php

declare(strict_types=1);

namespace App\Services\Planning;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Never reported: the error reporter would send the request along, and the
 * note is only meant for Claude.
 */
class TicketPlanFailed extends RuntimeException implements ShouldntReport {}
