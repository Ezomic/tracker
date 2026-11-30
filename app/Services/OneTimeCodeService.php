<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CodeVerification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Issues and verifies short-lived, single-use numeric codes stored in the cache.
 * The caller supplies the full cache key so different flows (login, re-auth)
 * keep their codes separate while sharing one implementation.
 */
class OneTimeCodeService
{
    private const TTL_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    public function issue(string $key): string
    {
        $code = (string) random_int(100000, 999999);

        $this->store($key, $code);

        return $code;
    }

    /**
     * Make the key answer like one holding a code (incorrect, then expired)
     * while no guess can match, so verifying does not reveal that nothing was
     * sent. The stored secret is longer than any code a form accepts.
     */
    public function issueUnmatchable(string $key): void
    {
        $this->store($key, Str::random(40));
    }

    public function verify(string $key, string $code): CodeVerification
    {
        $entry = Cache::get($key);
        $hash = is_array($entry) ? ($entry['hash'] ?? null) : null;
        $attempts = is_array($entry) ? ($entry['attempts'] ?? null) : null;

        if (! is_string($hash) || ! is_int($attempts) || $attempts >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return CodeVerification::Expired;
        }

        if (! Hash::check($code, $hash)) {
            Cache::put($key, ['hash' => $hash, 'attempts' => $attempts + 1], now()->addMinutes(self::TTL_MINUTES));

            return CodeVerification::Incorrect;
        }

        Cache::forget($key);

        return CodeVerification::Valid;
    }

    private function store(string $key, string $secret): void
    {
        Cache::put($key, ['hash' => Hash::make($secret), 'attempts' => 0], now()->addMinutes(self::TTL_MINUTES));
    }
}
