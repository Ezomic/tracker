<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocsSkipReason;
use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use App\Models\DocsSync;
use App\Models\Note;
use App\Services\GitHub\DocsFetch;
use App\Support\GitHubRepository;
use App\Support\TrustedOrganization;
use Illuminate\Support\Facades\DB;

class ApplyRepositoryDocsAction
{
    /**
     * Write one fetched run to the notes and record it, all or nothing. Null
     * when the settings changed while fetching, so the result no longer applies.
     */
    public function handle(DocsSync $started, DocsFetch $fetch): ?DocsSync
    {
        return DB::transaction(function () use ($started, $fetch): ?DocsSync {
            $sync = DocsSync::query()->with('project')->find($started->id);

            if ($sync === null || ! $this->stillApplies($sync, $started)) {
                return null;
            }

            $archived = $this->archive($sync, $fetch);
            [$imported, $updated] = $this->import($sync, $fetch);

            $skipped = $this->skipped($sync, $fetch);
            $folderMissing = $fetch->folderMissing ?? $sync->folder_missing;

            $sync->update([
                'head_sha' => $fetch->head,
                'status' => $skipped === [] && ! $folderMissing ? DocsSyncStatus::Succeeded : DocsSyncStatus::Partial,
                'error' => $folderMissing ? DocsSyncError::FolderMissing : null,
                'skipped' => $skipped === [] ? null : $skipped,
                'folder_missing' => $folderMissing,
                'imported_count' => $imported,
                'updated_count' => $updated,
                'archived_count' => $archived,
                'requested_at' => null,
                'finished_at' => now(),
                'succeeded_at' => now(),
            ]);

            return $sync;
        });
    }

    private function stillApplies(DocsSync $sync, DocsSync $started): bool
    {
        return $sync->enabled
            && $sync->repository === $started->repository
            && $sync->folder === $started->folder
            && $sync->head_sha === $started->head_sha
            && GitHubRepository::isLinkedTo($sync->project, $sync->repository)
            && TrustedOrganization::owns($sync->project);
    }

    /**
     * Archive the notes of vanished or unusable files and, after a full import,
     * those left over from a repository configured earlier.
     */
    private function archive(DocsSync $sync, DocsFetch $fetch): int
    {
        $gone = array_flip($fetch->archives);
        $full = $fetch->changed === null;

        $notes = Note::query()
            ->where('project_id', $sync->project_id)
            ->whereNotNull('source_path')
            ->get(['id', 'source_repository', 'source_path'])
            ->filter(fn (Note $note): bool => $note->source_repository === $sync->repository
                ? isset($gone[$note->source_path])
                : $full);

        Note::query()->whereKey($notes->modelKeys())->delete();

        return $notes->count();
    }

    /**
     * @return array{0: int, 1: int} how many notes appeared and how many changed
     */
    private function import(DocsSync $sync, DocsFetch $fetch): array
    {
        $imported = 0;
        $updated = 0;

        foreach ($fetch->imports as $path => ['sha' => $sha, 'file' => $file]) {
            $note = Note::withTrashed()
                ->where('project_id', $sync->project_id)
                ->where('source_repository', $sync->repository)
                ->where('source_path', $path)
                ->first() ?? (new Note)->forceFill([
                    'project_id' => $sync->project_id,
                    'source_repository' => $sync->repository,
                    'source_path' => $path,
                ]);

            $appears = ! $note->exists || $note->trashed();

            $note->forceFill([
                'title' => $file->title,
                'body' => $file->body,
                'source_sha' => $sha,
                'deleted_at' => null,
            ])->save();

            $appears ? $imported++ : $updated++;
        }

        return [$imported, $updated];
    }

    /**
     * Files left out stay reported until a later run looks at them again.
     *
     * @return array<string, string>
     */
    private function skipped(DocsSync $sync, DocsFetch $fetch): array
    {
        $earlier = $fetch->changed === null
            ? []
            : array_diff_key($sync->skipped ?? [], array_flip($fetch->changed));

        return [
            ...$earlier,
            ...array_map(fn (DocsSkipReason $reason): string => $reason->value, $fetch->skipped),
        ];
    }
}
