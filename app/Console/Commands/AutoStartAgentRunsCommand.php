<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\AutoStartAgentRunsAction;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('agents:start-ready')]
#[Description('Start Claude on tickets that can start, in projects that start it by themselves')]
class AutoStartAgentRunsCommand extends Command
{
    public function handle(AutoStartAgentRunsAction $action): int
    {
        Project::query()->where('agent_auto_start', true)->notArchived()->each(function (Project $project) use ($action): void {
            foreach ($action->handle($project) as $identifier) {
                $this->line("Started {$identifier}");
            }
        });

        return self::SUCCESS;
    }
}
