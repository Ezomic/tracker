<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Issue;
use App\Support\AgentRuns;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A field Claude's run was started from keeps its value while the run builds
 * the ticket, so what it builds still matches the ticket. Sending the same
 * value (the page saves the whole form) passes.
 */
final class UnchangedWhileAgentBuilds implements ValidationRule
{
    private ?bool $building = null;

    public function __construct(private readonly Issue $issue) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $current = $this->issue->getAttribute($attribute);

        // The page's form is trimmed on the way in, so compare trimmed.
        if (trim((string) (is_scalar($value) ? $value : '')) === trim((string) (is_scalar($current) ? $current : ''))) {
            return;
        }

        $this->building ??= AgentRuns::active($this->issue) !== null;

        if ($this->building) {
            $fail(AgentRuns::busyMessage());
        }
    }
}
