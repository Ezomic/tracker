<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SyncProjectDocsJob;
use App\Models\Project;
use App\Services\GitHub\GitHubDocsClient;
use App\Support\TrustedOrganization;
use Illuminate\Validation\ValidationException;

class RequestDocsSyncAction
{
    public function __construct(private readonly GitHubDocsClient $github) {}

    /**
     * Queue the same run the schedule makes.
     *
     * @throws ValidationException
     */
    public function handle(Project $project): void
    {
        $sync = $project->docsSync()->first();

        $refusal = match (true) {
            ! TrustedOrganization::owns($project) => __('Docs sync is not available to the organization of this project.'),
            ! $this->github->configured() => __('No GitHub token is set on this server.'),
            $sync === null || ! $sync->enabled => __('Switch docs sync on first.'),
            default => null,
        };

        if ($sync === null || $refusal !== null) {
            throw ValidationException::withMessages(['sync' => $refusal]);
        }

        $sync->update(['requested_at' => now()]);

        SyncProjectDocsJob::dispatch($project);
    }
}
