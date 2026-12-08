<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use RuntimeException;

/**
 * Starting the Claude workflow did not work. The reason is one of: busy (a run
 * started minutes ago), missing (no such repository or workflow file),
 * forbidden (the token may not start it) or error.
 */
class AgentRunFailed extends RuntimeException {}
