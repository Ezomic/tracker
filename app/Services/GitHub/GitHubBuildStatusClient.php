<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Support\Cast;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads the runners and workflow runs the build status shows, with the
 * instance's agent token. Every read is a conditional request: GitHub answers
 * an unchanged list with 304, which does not count against the token's rate
 * limit, and the answer kept from last time (compressed) is parsed again.
 */
class GitHubBuildStatusClient
{
    private const int TIMEOUT_SECONDS = 10;

    /** How long an answer and its ETag are kept for the next conditional request. */
    private const int ETAG_SECONDS = 6 * 3600;

    public function configured(): bool
    {
        return $this->token() !== '';
    }

    /**
     * GET an API path and parse the answer. On a 304 the answer kept from
     * last time is parsed.
     *
     * @template T
     *
     * @param  array<string, string|int>  $query
     * @param  callable(mixed): T  $parse
     * @return T
     *
     * @throws BuildStatusReadFailed
     */
    public function read(string $path, array $query, callable $parse): mixed
    {
        if (! $this->configured()) {
            throw new BuildStatusReadFailed('unconfigured', null);
        }

        $key = 'build-status:etag:'.sha1($path.'?'.http_build_query($query));
        $kept = Cache::get($key);
        $etag = is_array($kept) && is_string($kept['etag'] ?? null) && is_string($kept['body'] ?? null) ? $kept['etag'] : null;

        try {
            $response = Http::withToken($this->token())
                ->acceptJson()
                ->withHeaders(array_filter([
                    'X-GitHub-Api-Version' => '2022-11-28',
                    'If-None-Match' => $etag,
                ]))
                ->timeout(self::TIMEOUT_SECONDS)
                ->get('https://api.github.com'.$path, $query);
        } catch (ConnectionException) {
            throw new BuildStatusReadFailed('error', null);
        }

        if ($response->status() === 304 && $etag !== null) {
            $body = gzuncompress(Cast::string($kept['body']));

            return $parse($body === false ? null : json_decode($body, true));
        }

        if (! $response->successful()) {
            throw new BuildStatusReadFailed(match ($response->status()) {
                401, 403 => 'forbidden',
                404 => 'missing',
                default => 'error',
            }, $response->status());
        }

        $etag = $response->header('ETag');
        $body = gzcompress($response->body());

        if ($etag !== '' && $body !== false) {
            Cache::put($key, ['etag' => $etag, 'body' => $body], self::ETAG_SECONDS);
        }

        return $parse($response->json());
    }

    private function token(): string
    {
        $token = config('services.github.agent_token');

        return is_string($token) ? trim($token) : '';
    }
}
