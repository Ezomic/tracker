<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\BuildStatusController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DescriptionRevisionController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\IssueAgentContextController;
use App\Http\Controllers\IssueAgentController;
use App\Http\Controllers\IssueAgentProgressController;
use App\Http\Controllers\IssueAzureImageController;
use App\Http\Controllers\IssueChatController;
use App\Http\Controllers\IssueController;
use App\Http\Controllers\IssueDraftController;
use App\Http\Controllers\IssueImproveController;
use App\Http\Controllers\IssueReadinessAnswersController;
use App\Http\Controllers\IssueReadinessController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\NoteTicketsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\ProjectAgentAutoStartController;
use App\Http\Controllers\ProjectAgentRunController;
use App\Http\Controllers\ProjectAzureSyncController;
use App\Http\Controllers\ProjectDocsSyncController;
use App\Http\Controllers\ProjectInvitationController;
use App\Http\Controllers\ProjectMemberController;
use App\Http\Controllers\ProjectReadinessController;
use App\Http\Controllers\ProjectsController;
use App\Http\Controllers\ProjectWebhookController;
use App\Http\Controllers\PullRequestApprovalController;
use App\Http\Controllers\SavedViewController;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('home');

// Public: the accept flow handles guests by sending them to log in or register first.
Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::put('organizations/{organization:slug}/switch', [OrganizationController::class, 'switch'])
        ->name('organizations.switch');

    Route::get('projects', [ProjectsController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectsController::class, 'store'])->name('projects.store');
    Route::patch('projects/{project}', [ProjectsController::class, 'update'])->name('projects.update');

    Route::get('projects/{project:key}/members', [ProjectMemberController::class, 'index'])
        ->name('projects.members.index');
    Route::get('projects/{project:key}/members/options', [ProjectMemberController::class, 'options'])
        ->name('projects.members.options');
    Route::post('projects/{project:key}/members', [ProjectMemberController::class, 'store'])
        ->name('projects.members.store');
    Route::post('projects/{project:key}/invitations', [ProjectInvitationController::class, 'store'])
        ->name('projects.invitations.store');
    Route::patch('projects/{project:key}/members/{user}', [ProjectMemberController::class, 'update'])
        ->name('projects.members.update');
    Route::delete('projects/{project:key}/members/{user}', [ProjectMemberController::class, 'destroy'])
        ->name('projects.members.destroy');

    Route::get('projects/{project:key}/docs-sync', [ProjectDocsSyncController::class, 'show'])
        ->name('projects.docs-sync.show');
    Route::put('projects/{project:key}/docs-sync', [ProjectDocsSyncController::class, 'update'])
        ->name('projects.docs-sync.update');
    Route::post('projects/{project:key}/agent-runs', [ProjectAgentRunController::class, 'store'])->middleware('throttle:readiness-checks')->name('projects.agent-runs.store');
    Route::put('projects/{project:key}/readiness-auto', [ProjectReadinessController::class, 'update'])->name('projects.readiness-auto.update');
    Route::put('projects/{project:key}/agent-auto-start', [ProjectAgentAutoStartController::class, 'update'])->name('projects.agent-auto-start.update');
    Route::post('projects/{project:key}/docs-sync/run', [ProjectDocsSyncController::class, 'run'])
        ->name('projects.docs-sync.run');

    Route::get('projects/{project:key}/azure-sync', [ProjectAzureSyncController::class, 'show'])
        ->name('projects.azure-sync.show');
    Route::put('projects/{project:key}/azure-sync', [ProjectAzureSyncController::class, 'update'])
        ->name('projects.azure-sync.update');
    Route::post('projects/{project:key}/azure-sync/run', [ProjectAzureSyncController::class, 'run'])
        ->name('projects.azure-sync.run');

    Route::get('projects/{project:key}/webhooks', [ProjectWebhookController::class, 'index'])
        ->name('projects.webhooks.index');
    Route::post('projects/{project:key}/webhooks', [ProjectWebhookController::class, 'store'])
        ->name('projects.webhooks.store');
    Route::post('projects/{project:key}/webhooks/{webhook}/test', [ProjectWebhookController::class, 'test'])
        ->name('projects.webhooks.test');
    Route::patch('projects/{project:key}/webhooks/{webhook}', [ProjectWebhookController::class, 'update'])
        ->name('projects.webhooks.update');
    Route::delete('projects/{project:key}/webhooks/{webhook}', [ProjectWebhookController::class, 'destroy'])
        ->name('projects.webhooks.destroy');

    Route::get('issues', [IssueController::class, 'index'])->name('issues.index');
    Route::post('issues', [IssueController::class, 'store'])->name('issues.store');
    Route::post('issues/draft', IssueDraftController::class)->middleware('throttle:issue-drafts')->name('issues.draft');
    Route::patch('issues/bulk', [IssueController::class, 'bulk'])->name('issues.bulk');
    Route::get('issues/board', [IssueController::class, 'board'])->name('issues.board');
    Route::get('build-status', [BuildStatusController::class, 'index'])->middleware('throttle:build-status')->name('build-status.index');
    Route::get('build-status/badges', [BuildStatusController::class, 'badges'])->middleware('throttle:build-status')->name('build-status.badges');
    Route::get('issues/search', [IssueController::class, 'search'])->name('issues.search');
    Route::get('issues/{issue:identifier}', [IssueController::class, 'show'])->name('issues.show');
    Route::patch('issues/{issue:identifier}', [IssueController::class, 'update'])->name('issues.update');
    Route::patch('issues/{issue:identifier}/status', [IssueController::class, 'updateStatus'])->name('issues.updateStatus');
    Route::patch('issues/{issue:identifier}/azure-board', [IssueController::class, 'updateAzureBoard'])->name('issues.updateAzureBoard');
    Route::patch('issues/{issue:identifier}/reorder', [IssueController::class, 'reorder'])->name('issues.reorder');
    Route::patch('issues/{issue:identifier}/state', [IssueController::class, 'updateState'])->name('issues.updateState');
    Route::patch('issues/{issue:identifier}/parent', [IssueController::class, 'updateParent'])->name('issues.updateParent');
    Route::post('issues/{issue:identifier}/archive', [IssueController::class, 'archive'])->name('issues.archive');
    Route::post('issues/{issue:identifier}/unarchive', [IssueController::class, 'unarchive'])->name('issues.unarchive');
    Route::post('issues/{issue:identifier}/links', [IssueController::class, 'link'])->name('issues.links.store');
    Route::delete('issues/{issue:identifier}/links/{link}', [IssueController::class, 'unlink'])->name('issues.links.destroy');
    Route::post('issues/{issue:identifier}/watch', [IssueController::class, 'watch'])->name('issues.watch');
    Route::delete('issues/{issue:identifier}/watch', [IssueController::class, 'unwatch'])->name('issues.unwatch');
    Route::post('issues/{issue:identifier}/readiness', [IssueReadinessController::class, 'store'])->middleware('throttle:readiness-checks')->name('issues.readiness.store');
    Route::post('issues/{issue:identifier}/description-revisions', [DescriptionRevisionController::class, 'store'])->name('issues.description-revisions.store');
    Route::post('issues/{issue:identifier}/improve', IssueImproveController::class)->middleware('throttle:issue-drafts')->name('issues.improve');
    Route::post('issues/{issue:identifier}/agent', [IssueAgentController::class, 'store'])->middleware('throttle:readiness-checks')->name('issues.agent.store');
    Route::get('issues/{issue:identifier}/agent/progress', IssueAgentProgressController::class)->middleware('throttle:agent-progress')->name('issues.agent.progress');
    Route::post('issues/{issue:identifier}/agent/context', IssueAgentContextController::class)->middleware('throttle:agent-context-drafts')->name('issues.agent.context');
    Route::post('issues/{issue:identifier}/readiness/comment', [IssueReadinessController::class, 'comment'])->name('issues.readiness.comment');
    Route::post('issues/{issue:identifier}/readiness/answers', IssueReadinessAnswersController::class)->middleware('throttle:issue-drafts')->name('issues.readiness.answers');
    Route::post('issues/{issue:identifier}/chat', [IssueChatController::class, 'store'])->middleware('throttle:issue-chat')->name('issues.chat.store');
    Route::post('issues/{issue:identifier}/chat/{message}/undo', [IssueChatController::class, 'undo'])->name('issues.chat.undo');
    Route::post('issues/{issue:identifier}/pull-requests/{pullRequest}/approve', [PullRequestApprovalController::class, 'store'])->name('issues.pull-requests.approve');

    Route::post('issues/{issue:identifier}/comments', [CommentController::class, 'store'])->name('issues.comments.store');
    Route::patch('issues/{issue:identifier}/comments/{comment}', [CommentController::class, 'update'])->name('issues.comments.update');
    Route::delete('issues/{issue:identifier}/comments/{comment}', [CommentController::class, 'destroy'])->name('issues.comments.destroy');

    Route::post('issues/{issue:identifier}/attachments', [AttachmentController::class, 'store'])->name('issues.attachments.store');
    Route::get('issues/{issue:identifier}/attachments/{attachment}', [AttachmentController::class, 'show'])->name('issues.attachments.show');
    Route::delete('issues/{issue:identifier}/attachments/{attachment}', [AttachmentController::class, 'destroy'])->name('issues.attachments.destroy');
    Route::get('issues/{issue:identifier}/azure-images/{attachment}', [IssueAzureImageController::class, 'show'])
        ->middleware('throttle:60,1')
        ->name('issues.azure-images.show');

    Route::post('saved-views', [SavedViewController::class, 'store'])->name('saved-views.store');
    Route::delete('saved-views/{savedView}', [SavedViewController::class, 'destroy'])->name('saved-views.destroy');

    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.readAll');
    Route::patch('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // Project-scoped views. The uppercase-key constraint keeps these from shadowing
    // lowercase paths like /issues, /dashboard, or /settings.
    Route::get('{project:key}/tickets', [IssueController::class, 'index'])
        ->where('project', '[A-Z]{2,10}')
        ->name('projects.tickets');
    Route::get('{project:key}/board', [IssueController::class, 'board'])
        ->where('project', '[A-Z]{2,10}')
        ->name('projects.board');

    Route::scopeBindings()->group(function () {
        Route::get('{project:key}/notes', [NoteController::class, 'index'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.index');
        Route::post('{project:key}/notes', [NoteController::class, 'store'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.store');
        Route::get('{project:key}/notes/{note}', [NoteController::class, 'show'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.show');
        Route::patch('{project:key}/notes/{note}', [NoteController::class, 'update'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.update');
        Route::delete('{project:key}/notes/{note}', [NoteController::class, 'destroy'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.destroy');
        Route::post('{project:key}/notes/{note}/tickets/draft', [NoteTicketsController::class, 'draft'])
            ->where('project', '[A-Z]{2,10}')
            ->middleware('throttle:issue-drafts')
            ->name('projects.notes.tickets.draft');
        Route::post('{project:key}/notes/{note}/tickets', [NoteTicketsController::class, 'store'])
            ->where('project', '[A-Z]{2,10}')
            ->name('projects.notes.tickets.store');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
