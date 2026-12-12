<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ConvertAzureTasksToIssuesAction;
use App\Models\Project;
use App\Support\Cast;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('azure:tasks-to-issues {project : Project key} {issues* : Issue identifiers, e.g. PB-76} {--apply : Change the items; without it the command only lists what it would change}')]
#[Description('Turn the Azure Tasks of these issues into Issues, so the board shows them as cards.')]
class ConvertAzureTasksToIssuesCommand extends Command
{
    public function handle(ConvertAzureTasksToIssuesAction $action): int
    {
        $project = Project::query()->where('key', Cast::string($this->argument('project')))->firstOrFail();
        $apply = $this->option('apply');

        $results = $action->handle($project, Cast::strings($this->argument('issues')), $apply);

        foreach ($results as $result) {
            $this->line("{$result['issue']}: {$result['result']}");
        }

        if (! $apply) {
            $this->info('Nothing changed. Run again with --apply to change the items.');
        }

        return self::SUCCESS;
    }
}
