<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;

/**
 * An in-memory GitHub repository behind Http::fake: commits are full file
 * snapshots, and trees, blobs and comparisons are derived from them.
 */
final class FakeGitHub
{
    private const string API = 'https://api.github.com';

    public string $branch = 'main';

    public bool $treeTruncated = false;

    /** @var array<string, array{status: int, headers: array<string, string>}> */
    private array $failures = [];

    /** @var array<string, array<string, array{content: string, mode: string}>> commit => path => file */
    private array $commits = [];

    /** @var array<string, array{commit: string, dir: string}> */
    private array $trees = [];

    /** @var array<string, string> */
    private array $blobs = [];

    private ?string $head = null;

    /** @var array<string, array<string, mixed>> */
    private array $comparisons = [];

    /** @var list<string> */
    public array $requested = [];

    public function __construct(public readonly string $slug = 'acme/handbook') {}

    /**
     * @param  array<string, self>|list<self>  $repositories
     */
    public static function serve(array $repositories): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($repositories) {
            foreach ($repositories as $repository) {
                $prefix = self::API.'/repos/'.$repository->slug;

                if ($request->url() === $prefix || str_starts_with($request->url(), $prefix.'/')) {
                    return $repository->respond(substr($request->url(), strlen($prefix)));
                }
            }

            return Http::response(['message' => 'Not Found'], 404);
        });
    }

    /**
     * @param  array<string, string|null>  $changes  path => content, null deletes
     * @param  array<string, string>  $modes
     */
    public function commit(array $changes, array $modes = []): string
    {
        $files = $this->head === null ? [] : $this->commits[$this->head];

        foreach ($changes as $path => $content) {
            if ($content === null) {
                unset($files[$path]);

                continue;
            }

            $files[$path] = ['content' => $content, 'mode' => $modes[$path] ?? '100644'];
        }

        $sha = sha1('commit'.count($this->commits).$this->slug);
        $this->commits[$sha] = $files;

        return $this->head = $sha;
    }

    public function forcePush(array $files): string
    {
        $old = $this->head;
        $this->head = null;
        $sha = $this->commit($files);

        if ($old !== null) {
            unset($this->commits[$old]);
        }

        return $sha;
    }

    public function head(): string
    {
        return (string) $this->head;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function fail(string $pathPrefix, int $status, array $headers = []): void
    {
        $this->failures[$pathPrefix] = ['status' => $status, 'headers' => $headers];
    }

    public function recover(): void
    {
        $this->failures = [];
    }

    /**
     * @param  array<string, mixed>  $comparison
     */
    public function overrideComparison(string $base, array $comparison): void
    {
        $this->comparisons[$base] = $comparison;
    }

    public function blobRequests(): int
    {
        return count(array_filter($this->requested, fn (string $path): bool => str_starts_with($path, '/git/blobs/')));
    }

    private function respond(string $path): mixed
    {
        $this->requested[] = $path;

        foreach ($this->failures as $prefix => $failure) {
            if ($prefix === '' || str_starts_with($path, $prefix)) {
                return Http::response(['message' => 'nope'], $failure['status'], $failure['headers']);
            }
        }

        if ($path === '') {
            return Http::response(['default_branch' => $this->branch]);
        }

        if ($path === '/git/ref/heads/'.$this->branch) {
            return $this->head === null
                ? Http::response(['message' => 'Git Repository is empty.'], 409)
                : Http::response(['object' => ['sha' => $this->head]]);
        }

        if (preg_match('#^/git/trees/([0-9a-f]+)(\?recursive=1)?$#', $path, $matches) === 1) {
            return $this->tree($matches[1], isset($matches[2]));
        }

        if (preg_match('#^/git/blobs/([0-9a-f]+)$#', $path, $matches) === 1) {
            Assert::assertArrayHasKey($matches[1], $this->blobs);

            return Http::response([
                'encoding' => 'base64',
                'content' => chunk_split(base64_encode($this->blobs[$matches[1]]), 60, "\n"),
            ]);
        }

        if (preg_match('#^/compare/([0-9a-f]+)\.\.\.([0-9a-f]+)$#', $path, $matches) === 1) {
            return $this->compare($matches[1], $matches[2]);
        }

        return Http::response(['message' => 'Not Found'], 404);
    }

    private function tree(string $sha, bool $recursive): mixed
    {
        ['commit' => $commit, 'dir' => $dir] = $this->trees[$sha] ?? ['commit' => $sha, 'dir' => ''];

        if (! isset($this->commits[$commit])) {
            return Http::response(['message' => 'Not Found'], 404);
        }

        $entries = [];

        foreach ($this->commits[$commit] as $path => $file) {
            if (! str_starts_with($path, $dir)) {
                continue;
            }

            $segments = explode('/', substr($path, strlen($dir)));

            for ($depth = 1; $depth < count($segments); $depth++) {
                $name = implode('/', array_slice($segments, 0, $depth));

                if ($depth === 1 || $recursive) {
                    $treeSha = sha1("tree{$commit}{$dir}{$name}");
                    $this->trees[$treeSha] = ['commit' => $commit, 'dir' => "{$dir}{$name}/"];
                    $entries[$name] = ['path' => $name, 'type' => 'tree', 'mode' => '040000', 'sha' => $treeSha];
                }
            }

            if (count($segments) === 1 || $recursive) {
                $name = implode('/', $segments);
                $blobSha = sha1($file['content']);
                $this->blobs[$blobSha] = $file['content'];
                $entries[$name] = [
                    'path' => $name,
                    'type' => 'blob',
                    'mode' => $file['mode'],
                    'sha' => $blobSha,
                    'size' => strlen($file['content']),
                ];
            }
        }

        return Http::response(['tree' => array_values($entries), 'truncated' => $recursive && $this->treeTruncated]);
    }

    private function compare(string $base, string $head): mixed
    {
        if (isset($this->comparisons[$base])) {
            return Http::response($this->comparisons[$base]);
        }

        if (! isset($this->commits[$base], $this->commits[$head])) {
            return Http::response(['message' => 'Not Found'], 404);
        }

        $before = $this->commits[$base];
        $after = $this->commits[$head];
        $removed = array_diff_key($before, $after);
        $files = [];

        foreach ($after as $path => $file) {
            if (isset($before[$path])) {
                if ($before[$path] !== $file) {
                    $files[] = ['filename' => $path, 'status' => 'modified'];
                }

                continue;
            }

            $previous = array_search($file, $removed, true);

            if ($previous !== false) {
                unset($removed[$previous]);
                $files[] = ['filename' => $path, 'status' => 'renamed', 'previous_filename' => $previous];

                continue;
            }

            $files[] = ['filename' => $path, 'status' => 'added'];
        }

        foreach (array_keys($removed) as $path) {
            $files[] = ['filename' => $path, 'status' => 'removed'];
        }

        return Http::response(['status' => 'ahead', 'files' => $files]);
    }
}
