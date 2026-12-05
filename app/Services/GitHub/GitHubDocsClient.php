<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Enums\DocsSyncError;
use App\Support\Cast;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Read-only access to repository contents with the instance-wide token. Callers
 * pass an "owner/name" they have already checked against the project's links.
 */
class GitHubDocsClient
{
    /** The compare endpoint lists at most this many files, silently. */
    private const int COMPARE_FILE_LIMIT = 300;

    private const int TIMEOUT_SECONDS = 20;

    public function configured(): bool
    {
        return $this->token() !== '';
    }

    public function defaultBranch(string $repository): string
    {
        $response = $this->get($repository, '');
        $this->guard($response, DocsSyncError::RepositoryNotFound);
        $branch = $response->json('default_branch');

        return is_string($branch) && $branch !== '' ? $branch : $this->unreadable();
    }

    public function headCommit(string $repository, string $branch): string
    {
        $path = implode('/', array_map(rawurlencode(...), explode('/', $branch)));
        $response = $this->get($repository, "/git/ref/heads/{$path}");

        if ($response->status() === 409) {
            throw new DocsSyncFailed(DocsSyncError::RepositoryEmpty);
        }

        $this->guard($response);

        return $this->sha($response->json('object.sha'));
    }

    /**
     * The paths that differ between two commits, both sides of a rename
     * included. Null when GitHub cannot give the complete list: the old commit
     * is gone, history was rewritten, or the list was cut off.
     *
     * @return list<string>|null
     */
    public function changedPaths(string $repository, string $base, string $head): ?array
    {
        $response = $this->get($repository, '/compare/'.$this->sha($base).'...'.$head);

        if (in_array($response->status(), [404, 422], true)) {
            return null;
        }

        $this->guard($response);
        $files = $response->json('files');

        if (! in_array($response->json('status'), ['ahead', 'identical'], true)
            || ! is_array($files)
            || count($files) >= self::COMPARE_FILE_LIMIT) {
            return null;
        }

        $paths = [];

        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['filename'] ?? null)) {
                $this->unreadable();
            }

            $paths[] = $file['filename'];

            if (is_string($file['previous_filename'] ?? null)) {
                $paths[] = $file['previous_filename'];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return list<array{path: string, type: string, mode: string, sha: string, size: int}>
     */
    public function tree(string $repository, string $sha, bool $recursive = false): array
    {
        $response = $this->get($repository, "/git/trees/{$sha}".($recursive ? '?recursive=1' : ''));
        $this->guard($response);

        if ($response->json('truncated') === true) {
            throw new DocsSyncFailed(DocsSyncError::TreeTruncated);
        }

        $tree = $response->json('tree');

        if (! is_array($tree)) {
            $this->unreadable();
        }

        $entries = [];

        foreach ($tree as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null)) {
                $this->unreadable();
            }

            $entries[] = [
                'path' => $entry['path'],
                'type' => Cast::string($entry['type'] ?? null),
                'mode' => Cast::string($entry['mode'] ?? null),
                'sha' => $this->sha($entry['sha'] ?? null),
                'size' => Cast::int($entry['size'] ?? null),
            ];
        }

        return $entries;
    }

    public function blob(string $repository, string $sha): string
    {
        $response = $this->get($repository, '/git/blobs/'.$this->sha($sha));
        $this->guard($response);
        $content = $response->json('content');

        if ($response->json('encoding') !== 'base64' || ! is_string($content)) {
            $this->unreadable();
        }

        $bytes = base64_decode(str_replace(["\r", "\n"], '', $content), true);

        return $bytes === false ? $this->unreadable() : $bytes;
    }

    /**
     * Redirects are not followed: a renamed or transferred repository is no
     * longer the one the project links, and the token stays with api.github.com.
     */
    private function get(string $repository, string $path): Response
    {
        try {
            return Http::withToken($this->token())
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])
                ->withUserAgent('tracker-docs-sync')
                ->withoutRedirecting()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get("https://api.github.com/repos/{$repository}{$path}");
        } catch (ConnectionException) {
            throw new DocsSyncFailed(DocsSyncError::Unreachable);
        }
    }

    private function guard(Response $response, DocsSyncError $notFound = DocsSyncError::GitHubError): void
    {
        if ($response->status() === 200) {
            return;
        }

        $limited = $response->status() === 429 || ($response->status() === 403
            && ($response->header('X-RateLimit-Remaining') === '0' || $response->header('Retry-After') !== ''));

        throw new DocsSyncFailed(match (true) {
            $limited => DocsSyncError::RateLimited,
            $response->redirect() => DocsSyncError::RepositoryMoved,
            $response->status() === 401 => DocsSyncError::TokenRejected,
            $response->status() === 403 => DocsSyncError::Forbidden,
            $response->status() === 404 => $notFound,
            default => DocsSyncError::GitHubError,
        });
    }

    private function sha(mixed $sha): string
    {
        return is_string($sha) && preg_match('/\A[0-9a-f]{40,64}\z/', $sha) === 1 ? $sha : $this->unreadable();
    }

    private function unreadable(): never
    {
        throw new DocsSyncFailed(DocsSyncError::UnexpectedResponse);
    }

    private function token(): string
    {
        return trim(Cast::string(config('services.github.docs_token')));
    }
}
