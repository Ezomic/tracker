<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocsSkipReason;
use App\Enums\DocsSyncError;
use App\Models\DocsSync;
use App\Models\Note;
use App\Services\GitHub\DocsFetch;
use App\Services\GitHub\DocsSyncFailed;
use App\Services\GitHub\GitHubDocsClient;
use App\Support\Cast;
use App\Support\MarkdownFile;

class FetchRepositoryDocsAction
{
    private const int MAX_FILES = 500;

    private const int MAX_TOTAL_BYTES = 20 * 1024 * 1024;

    /** Git's modes for ordinary files; symbolic links and submodules are left out. */
    private const array FILE_MODES = ['100644', '100755'];

    public function __construct(private readonly GitHubDocsClient $github) {}

    /**
     * Read what has to change to bring the project's synced notes up to the head
     * of the default branch. Writes nothing.
     */
    public function handle(DocsSync $sync): DocsFetch
    {
        $repository = $sync->repository;
        $head = $this->github->headCommit($repository, $this->github->defaultBranch($repository));

        if ($sync->head_sha === $head) {
            return new DocsFetch($head, changed: []);
        }

        $changed = $this->changedInFolder($sync, $head);

        if ($changed === []) {
            return new DocsFetch($head, changed: []);
        }

        $files = $this->folderFiles($repository, $head, $sync->folder);
        $notes = Note::withTrashed()
            ->where('project_id', $sync->project_id)
            ->where('source_repository', $repository)
            ->whereNotNull('source_path')
            ->get(['id', 'source_path', 'source_sha', 'deleted_at'])
            ->keyBy('source_path');

        $paths = $changed ?? array_values(array_unique([
            ...array_keys($files ?? []),
            ...Cast::strings($notes->pluck('source_path')->all()),
        ]));

        $wanted = [];
        $archives = [];
        $skipped = [];

        foreach ($paths as $path) {
            $file = $files[$path] ?? null;
            $note = $notes->get($path);

            if ($file === null) {
                $archives[] = $path;
            } elseif ($note !== null && ! $note->trashed() && $note->source_sha === $file['sha']) {
                continue;
            } elseif ($file['size'] > MarkdownFile::MAX_BYTES) {
                $skipped[$path] = DocsSkipReason::TooLarge;
                $archives[] = $path;
            } else {
                $wanted[$path] = $file;
            }
        }

        $this->guardVolume($wanted);

        $imports = [];

        foreach ($wanted as $path => $file) {
            $parsed = MarkdownFile::parse($path, $this->github->blob($repository, $file['sha']));

            if ($parsed instanceof DocsSkipReason) {
                $skipped[$path] = $parsed;
                $archives[] = $path;
            } else {
                $imports[$path] = ['sha' => $file['sha'], 'file' => $parsed];
            }
        }

        return new DocsFetch($head, $imports, $archives, $skipped, $changed, $files === null);
    }

    /**
     * @return list<string>|null null when everything has to be read again
     */
    private function changedInFolder(DocsSync $sync, string $head): ?array
    {
        if ($sync->head_sha === null) {
            return null;
        }

        $changed = $this->github->changedPaths($sync->repository, $sync->head_sha, $head);

        return $changed === null ? null : array_values(array_filter(
            $changed,
            fn (string $path): bool => str_starts_with($path, $sync->folder) && MarkdownFile::isMarkdownPath($path),
        ));
    }

    /**
     * The markdown files under the folder, found by walking down to it so the
     * size of the rest of the repository does not matter.
     *
     * @return array<string, array{sha: string, size: int}>|null null when the folder does not exist
     */
    private function folderFiles(string $repository, string $head, string $folder): ?array
    {
        $tree = $head;

        foreach (explode('/', rtrim($folder, '/')) as $segment) {
            $tree = collect($this->github->tree($repository, $tree))
                ->first(fn (array $entry): bool => $entry['path'] === $segment && $entry['type'] === 'tree')['sha'] ?? null;

            if ($tree === null) {
                return null;
            }
        }

        $files = [];

        foreach ($this->github->tree($repository, $tree, recursive: true) as $entry) {
            if ($entry['type'] === 'blob'
                && in_array($entry['mode'], self::FILE_MODES, true)
                && MarkdownFile::isMarkdownPath($entry['path'])) {
                $files[$folder.$entry['path']] = ['sha' => $entry['sha'], 'size' => $entry['size']];
            }
        }

        return $files;
    }

    /**
     * @param  array<array{sha: string, size: int}>  $files
     */
    private function guardVolume(array $files): void
    {
        if (count($files) > self::MAX_FILES || array_sum(array_column($files, 'size')) > self::MAX_TOTAL_BYTES) {
            throw new DocsSyncFailed(DocsSyncError::TooMuch);
        }
    }
}
