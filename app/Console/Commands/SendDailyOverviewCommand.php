<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\BuildDailyOverviewAction;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Mail\DailyOverviewMail;
use App\Models\Project;
use App\Models\User;
use App\Services\Integrations;
use App\Support\Cast;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * @phpstan-import-type Overview from BuildDailyOverviewAction
 */
#[Signature('overview:daily')]
#[Description('Mail each product owner what waits on them and what Claude did since yesterday')]
class SendDailyOverviewCommand extends Command
{
    public function handle(BuildDailyOverviewAction $build, Integrations $integrations): int
    {
        /** @var array<int, list<Overview>> $perUser */
        $perUser = [];

        Project::query()->notArchived()->where('claude_enabled', true)->with('organization')->orderBy('name')
            ->each(function (Project $project) use ($build, $integrations, &$perUser): void {
                if (! $integrations->claude($project) || ($overview = $build->handle($project)) === null) {
                    return;
                }

                foreach ($this->owners($project) as $userId) {
                    $perUser[$userId][] = $overview;
                }
            });

        foreach ($perUser as $userId => $projects) {
            $user = User::query()->find($userId);

            if ($user !== null) {
                Mail::to($user)->queue(new DailyOverviewMail($projects));
                $this->line("Sent to {$user->email}");
            }
        }

        return self::SUCCESS;
    }

    /**
     * The people who own the project's work: the organization's owners and
     * the project's admins.
     *
     * @return list<int>
     */
    private function owners(Project $project): array
    {
        $owners = $project->organization?->members()->wherePivot('role', OrganizationRole::Owner->value)->pluck('users.id')->all() ?? [];
        $admins = $project->members()->wherePivot('level', ProjectLevel::Admin->value)->pluck('users.id')->all();

        return array_values(array_unique(array_map(fn (mixed $id): int => Cast::int($id), [...$owners, ...$admins])));
    }
}
