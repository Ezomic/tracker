<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A folder inside a repository, relative to its root: "docs/" or
 * "docs/architecture". The root itself is not accepted.
 */
class RepositoryFolder implements ValidationRule
{
    private const int MAX_CHARACTERS = 200;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->passes($value)) {
            $fail(__('Enter a folder inside the repository, such as docs/.'));
        }
    }

    private function passes(string $folder): bool
    {
        // The u flag also fails on invalid UTF-8.
        if (preg_match('/\A[^\p{Cc}\\\\]*\z/u', $folder) !== 1 || mb_strlen($folder) > self::MAX_CHARACTERS) {
            return false;
        }

        return array_intersect(explode('/', rtrim($folder, '/')), ['', '.', '..']) === [];
    }
}
