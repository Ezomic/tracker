<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganizationRole;
use App\Models\Issue;
use App\Models\User;
use App\Notifications\IssueNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/**
 * A field changed in both the tracker and Azure Boards. Azure's value is kept;
 * the tracker's lost value goes into the timeline, and whoever looks after the
 * issue hears about it.
 */
class RecordAzureConflictAction
{
    public const string ACTIVITY = 'azure_conflict';

    public const string ACTOR = 'Azure Boards';

    public function handle(Issue $issue, string $field, ?string $kept, ?string $lost): void
    {
        $issue->recordActivity(self::ACTIVITY, [
            'field' => $field,
            'kept' => $kept,
            'lost' => $lost,
        ]);

        Notification::send($this->recipients($issue), new IssueNotification(self::ACTIVITY, $issue, self::ACTOR));
    }

    /**
     * The assignee, or else the project's admins.
     *
     * @return Collection<int, User>
     */
    private function recipients(Issue $issue): Collection
    {
        $assignee = $issue->assignee_id === null ? null : User::find($issue->assignee_id);

        if ($assignee !== null) {
            return new Collection([$assignee]);
        }

        $project = $issue->project;

        return User::query()
            ->where(fn (Builder $query) => $query
                ->whereHas('projects', fn (Builder $projects) => $projects->whereKey($project->id))
                ->orWhereHas('organizations', fn (Builder $organizations) => $organizations
                    ->whereKey($project->organization_id)
                    ->whereIn('organization_user.role', [OrganizationRole::Owner->value, OrganizationRole::Admin->value])))
            ->get()
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('manageAzureSync', $project))
            ->values();
    }
}
