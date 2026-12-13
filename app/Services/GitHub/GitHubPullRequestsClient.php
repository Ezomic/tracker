<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Lists a repository's pull requests with a token the caller chose for it.
 * Callers pass an "owner/name" they have already checked against the
 * project's links.
 */
class GitHubPullRequestsClient
{
    public const int PER_PAGE = 100;

    private const int TIMEOUT_SECONDS = 20;

    /**
     * The pull requests updated at or after $since, most recently updated
     * first, read page by page until one is older or $maxPages are read.
     * Without $since, the first $maxPages pages.
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws PullRequestPollFailed
     */
    public function updatedSince(string $repository, string $token, ?CarbonImmutable $since, int $maxPages): array
    {
        $pullRequests = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $batch = $this->page($repository, $token, $page);

            foreach ($batch as $pullRequest) {
                $updated = is_string($pullRequest['updated_at'] ?? null) ? CarbonImmutable::parse($pullRequest['updated_at']) : null;

                if ($since !== null && $updated !== null && $updated->lessThan($since)) {
                    return $pullRequests;
                }

                $pullRequests[] = $pullRequest;
            }

            if (count($batch) < self::PER_PAGE) {
                break;
            }
        }

        return $pullRequests;
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws PullRequestPollFailed
     */
    private function page(string $repository, string $token, int $page): array
    {
        $parts = array_map(rawurlencode(...), explode('/', $repository, 2));

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
                ->timeout(self::TIMEOUT_SECONDS)
                ->get('https://api.github.com/repos/'.implode('/', $parts).'/pulls', [
                    'state' => 'all',
                    'sort' => 'updated',
                    'direction' => 'desc',
                    'per_page' => self::PER_PAGE,
                    'page' => $page,
                ]);
        } catch (ConnectionException) {
            throw new PullRequestPollFailed('unreachable');
        }

        if (! $response->successful()) {
            throw new PullRequestPollFailed(match ($response->status()) {
                401 => 'token_rejected',
                403, 429 => 'forbidden_or_rate_limited',
                404 => 'repository_not_found',
                default => 'error_'.$response->status(),
            });
        }

        $body = $response->json();

        if (! is_array($body) || ! array_is_list($body)) {
            throw new PullRequestPollFailed('unreadable');
        }

        return array_values(array_filter($body, is_array(...)));
    }
}
