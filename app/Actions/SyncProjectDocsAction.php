<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\DocsSyncError;
use App\Models\DocsSync;
use App\Models\Project;
use App\Services\GitHub\DocsSyncFailed;
use App\Services\GitHub\GitHubDocsClient;
use App\Support\GitHubRepository;
use App\Support\TrustedOrganization;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncProjectDocsAction
{
    /** Longer than any run may take, so a lock outlives its run only if the process died. */
    public const int LOCK_SECONDS = 600;

    public function __construct(
        private readonly GitHubDocsClient $github,
        private readonly FetchRepositoryDocsAction $fetch,
        private readonly ApplyRepositoryDocsAction $apply,
        private readonly RecordDocsSyncFailureAction $failure,
        private readonly RevokeDocsSyncAction $revoke,
    ) {}

    public static function lockName(int $projectId): string
    {
        return "docs-sync:{$projectId}";
    }

    /**
     * Run one sync, scheduled or asked for. Null when nothing was recorded: no
     * token or trusted organization, sync off, another run in progress, or
     * settings changed meanwhile.
     */
    public function handle(Project $project): ?DocsSync
    {
        if (! $this->github->configured() || TrustedOrganization::id() === null) {
            return null;
        }

        $lock = Cache::lock(self::lockName($project->id), self::LOCK_SECONDS);

        if ($lock->get() === false) {
            return null;
        }

        try {
            return $this->run($project);
        } finally {
            $lock->release();
        }
    }

    private function run(Project $project): ?DocsSync
    {
        // Read afresh: a queued or scheduled run may hold links from a while ago.
        $current = Project::query()->with('docsSync')->find($project->id);
        $sync = $current?->docsSync;

        if ($current === null || $sync === null || ! $sync->enabled) {
            return null;
        }

        if (! TrustedOrganization::owns($current)) {
            return $this->revoke->handle($sync);
        }

        try {
            if (! GitHubRepository::isLinkedTo($current, $sync->repository)) {
                throw new DocsSyncFailed(DocsSyncError::RepositoryNotLinked);
            }

            return $this->apply->handle($sync, $this->fetch->handle($sync));
        } catch (DocsSyncFailed $failed) {
            return $this->failure->handle($sync, $failed->error);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failure->handle($sync, DocsSyncError::Unexpected);
        }
    }
}
