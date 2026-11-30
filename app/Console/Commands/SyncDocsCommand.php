<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SyncProjectDocsAction;
use App\Enums\DocsSyncStatus;
use App\Models\DocsSync;
use App\Models\Project;
use App\Services\GitHub\GitHubDocsClient;
use App\Support\TrustedOrganization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('docs:sync')]
#[Description('Bring synced project notes up to date with their repository')]
class SyncDocsCommand extends Command
{
    public function handle(SyncProjectDocsAction $action, GitHubDocsClient $github): int
    {
        // Checked before the token, so a mistyped id shows up while deploying.
        $trusted = TrustedOrganization::id();

        if ($trusted === null) {
            $this->explainMissingOrganization();

            return self::SUCCESS;
        }

        if (! $github->configured()) {
            $this->info('GITHUB_DOCS_TOKEN is not set, so no documents are synced.');

            return self::SUCCESS;
        }

        // Archived projects are left alone, unless they are outside the trusted
        // organization and so have to lose their synced notes.
        $projects = Project::query()
            ->where(fn (Builder $query) => $query
                ->whereNull('archived_at')
                ->orWhereNull('organization_id')
                ->orWhere('organization_id', '!=', $trusted))
            ->whereHas('docsSync', fn (Builder $query) => $query->where('enabled', true))
            ->orderBy('key')
            ->get();

        $failed = false;

        foreach ($projects as $project) {
            $sync = $action->handle($project);
            $this->line("{$project->key}: {$this->summary($sync)}");
            $failed = $failed || $sync?->error?->isInfrastructure() === true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function explainMissingOrganization(): void
    {
        $configured = TrustedOrganization::configuredId();

        if ($configured === null) {
            $this->info('GITHUB_DOCS_ORGANIZATION_ID is not set to an organization id, so no documents are synced.');

            return;
        }

        $this->warn("GITHUB_DOCS_ORGANIZATION_ID is {$configured}, but no organization has that id, so no documents are synced.");
    }

    private function summary(?DocsSync $sync): string
    {
        if ($sync === null) {
            return 'skipped, another run or a settings change got there first.';
        }

        if ($sync->status === DocsSyncStatus::Failed) {
            return "failed. {$sync->error?->description()}";
        }

        $lines = ["{$sync->imported_count} imported, {$sync->updated_count} updated, {$sync->archived_count} archived."];

        if ($sync->error !== null) {
            $lines[] = $sync->error->description();
        }

        foreach ($sync->skipped ?? [] as $path => $reason) {
            $lines[] = "  left out {$path} ({$reason})";
        }

        return implode(PHP_EOL, $lines);
    }
}
