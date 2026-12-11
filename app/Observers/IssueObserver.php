<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\NotifyIssueWebhooksAction;
use App\Actions\PushIssueToAzureAction;
use App\Actions\QueueReadinessCheckAction;
use App\Actions\RecordDescriptionRevisionAction;
use App\Actions\ReorderIssueAction;
use App\Actions\WatchIssueAction;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Enums\WebhookEvent;
use App\Jobs\PushIssueToAzureJob;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\User;
use App\Notifications\IssueNotification;
use App\Support\IssueSearch;
use App\Support\RelatedTickets;
use Illuminate\Support\Facades\Notification;

class IssueObserver
{
    /**
     * An issue is assigned to a member or to a typed-in name, never both: the
     * one just set wins, so every write path (form, API, bulk, sync) switches
     * cleanly between the two.
     */
    public function saving(Issue $issue): void
    {
        if ($issue->isDirty('assignee_id') && $issue->assignee_id !== null) {
            $issue->assignee_name = null;
        } elseif ($issue->isDirty('assignee_name') && $issue->assignee_name !== null) {
            $issue->assignee_id = null;
        }
    }

    public function created(Issue $issue): void
    {
        $issue->recordActivity('created');

        app(NotifyIssueWebhooksAction::class)->handle($issue, WebhookEvent::Created->value);
        app(ReorderIssueAction::class)->toTop($issue);

        // Filing an issue subscribes you to it. The owner is whoever filed it,
        // which for a service account is nobody worth notifying, and autoWatch
        // handles the null.
        app(WatchIssueAction::class)->autoWatch($issue, $issue->owner);

        IssueSearch::index($issue);

        $this->sendToAzure($issue, created: true);

        app(QueueReadinessCheckAction::class)->handle($issue);
    }

    public function updated(Issue $issue): void
    {
        if ($issue->wasChanged(['title', 'description', 'identifier'])) {
            IssueSearch::index($issue);
        }

        if ($issue->wasChanged(['title', 'description', 'technical'])) {
            app(QueueReadinessCheckAction::class)->handle($issue);
        }

        if ($issue->wasChanged('technical')) {
            $issue->recordActivityCollapsing('technical_edited');
        }

        if ($issue->wasChanged('status')) {
            $issue->recordActivity('status_changed', [
                'from' => ($from = $issue->getOriginal('status')) instanceof IssueStatus ? $from->value : null,
                'to' => $issue->status->value,
            ]);

            app(NotifyIssueWebhooksAction::class)->handle($issue, WebhookEvent::StatusChanged->value);
            $this->notifyWatchers($issue, 'issue_status_changed');

            // A ticket that waited on this one may be able to start now, or no longer.
            foreach (RelatedTickets::waitingOn($issue) as $waiting) {
                app(QueueReadinessCheckAction::class)->handle($waiting);
            }
        }

        if ($issue->wasChanged(['assignee_id', 'assignee_name'])) {
            $issue->recordActivity('assigned', [
                'to' => $issue->assignee_id !== null ? $issue->assignee?->name : $issue->assignee_name,
            ]);
            app(NotifyIssueWebhooksAction::class)->handle($issue, WebhookEvent::Assigned->value);
        }

        if ($issue->wasChanged('assignee_id')) {
            $this->notifyAssignee($issue);

            if ($issue->assignee_id !== null) {
                app(WatchIssueAction::class)->autoWatch($issue, User::find($issue->assignee_id));
            }
        }

        if ($issue->wasChanged('priority')) {
            $issue->recordActivity('priority_changed', [
                'from' => ($from = $issue->getOriginal('priority')) instanceof IssuePriority ? $from->value : null,
                'to' => $issue->priority->value,
            ]);
        }

        if ($issue->wasChanged('type')) {
            $issue->recordActivity('type_changed', [
                'from' => ($from = $issue->getOriginal('type')) instanceof IssueType ? $from->value : null,
                'to' => $issue->type->value,
            ]);
        }

        if ($issue->wasChanged('parent_id')) {
            $issue->recordActivity('parent_changed', [
                'from' => Issue::query()->whereKey($issue->getOriginal('parent_id'))->value('identifier'),
                'to' => $issue->parent?->identifier,
            ]);
        }

        if ($issue->wasChanged('title')) {
            $issue->recordActivityCollapsing('renamed', [
                'from' => $issue->getOriginal('title'),
                'to' => $issue->title,
            ]);
        }

        if ($issue->wasChanged('description')) {
            $issue->recordActivityCollapsing('description_edited');

            // Still the text from before this save: the original syncs after the updated event.
            $previous = $issue->getOriginal('description');
            app(RecordDescriptionRevisionAction::class)->handle($issue, is_string($previous) ? $previous : null, auth()->user());
        }

        if ($issue->wasChanged('archived_at')) {
            $archived = $issue->archived_at !== null;

            $archived
                ? $issue->recordActivity('archived', ['reason' => $issue->archive_reason])
                : $issue->recordActivity('unarchived');

            app(NotifyIssueWebhooksAction::class)->handle(
                $issue,
                ($archived ? WebhookEvent::Archived : WebhookEvent::Restored)->value,
            );
        }

        if ($issue->wasChanged(['title', 'description', 'status', 'parent_id', 'azure_board'])) {
            $this->sendToAzure($issue, created: false);
        }
    }

    public function deleted(Issue $issue): void
    {
        IssueSearch::forget($issue);
    }

    /**
     * Queue the push for a project that sends its changes to Azure. A new
     * issue joins its parent's board, else the default one; issues from before
     * the sync, and those another app filed, stay out of Azure.
     */
    private function sendToAzure(Issue $issue, bool $created): void
    {
        $ours = $created ? $issue->source === null : $issue->azure_board !== null;

        if (PushIssueToAzureAction::paused() || ! $ours || ! in_array($issue->source, [null, AzureSync::SOURCE], true)) {
            return;
        }

        $sync = AzureSync::pushingFor($issue->project_id);

        if ($sync === null || ($sync->push_status_only && ($created || ! $issue->wasChanged('status')))) {
            return;
        }

        if ($created) {
            $board = $issue->parent_id === null ? null : Issue::query()->whereKey($issue->parent_id)->value('azure_board');
            $board = is_string($board) ? $board : $sync->default_board;

            if ($board === null) {
                return;
            }

            $issue->forceFill(['azure_board' => $board])->saveQuietly();
        }

        PushIssueToAzureJob::dispatch($issue);
    }

    /**
     * Tell everyone following this issue, except whoever caused the change.
     * The assignee is included by notifiable() whether or not they watch.
     */
    private function notifyWatchers(Issue $issue, string $event): void
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return;
        }

        Notification::send($issue->notifiable($actor), new IssueNotification($event, $issue, $actor));
    }

    // Notify the new assignee, unless they assigned it to themselves or the change
    // came from an unauthenticated context (e.g. a GitHub webhook). The assignee is
    // loaded by id rather than via the relation, which may be stale after the change.
    private function notifyAssignee(Issue $issue): void
    {
        $actor = auth()->user();

        if ($actor === null || $issue->assignee_id === null || $issue->assignee_id === $actor->id) {
            return;
        }

        User::find($issue->assignee_id)?->notify(new IssueNotification('issue_assigned', $issue, $actor));
    }
}
