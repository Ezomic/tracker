<?php

declare(strict_types=1);

use App\Actions\RecordDescriptionRevisionAction;
use App\Enums\ProjectLevel;
use App\Models\Issue;
use App\Models\IssueDescriptionRevision;
use App\Models\Project;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{0: User, 1: Issue, 2: Project}
 */
function historyTicket(): array
{
    $project = Project::factory()->create();
    $user = member($project, ProjectLevel::Write);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'description' => 'First text.']);

    return [$user, $issue, $project];
}

function editDescription(User $user, Issue $issue, string $text): void
{
    test()->actingAs($user)->patch("/issues/{$issue->identifier}", [
        'title' => $issue->title,
        'description' => $text,
        'type' => $issue->type->value,
        'priority' => $issue->priority->value,
        'parent_id' => '',
        'assignee_id' => '',
        'labels' => [],
    ])->assertSessionHasNoErrors();
}

it('keeps the text from before a change', function () {
    [$user, $issue] = historyTicket();

    editDescription($user, $issue, 'Second text.');

    $revision = $issue->descriptionRevisions()->sole();
    expect($revision->description)->toBe('First text.')
        ->and($revision->user_id)->toBe($user->id)
        ->and($revision->reason)->toBeNull();
});

it('counts a burst of autosaves by one person as one change', function () {
    [$user, $issue] = historyTicket();

    editDescription($user, $issue, 'Second');
    editDescription($user, $issue->refresh(), 'Second text');
    editDescription($user, $issue->refresh(), 'Second text.');

    expect($issue->descriptionRevisions()->pluck('description')->all())->toBe(['First text.']);

    $this->travel(RecordDescriptionRevisionAction::MERGE_SECONDS + 1)->seconds();
    editDescription($user, $issue->refresh(), 'Third text.');

    expect($issue->descriptionRevisions()->orderBy('id')->pluck('description')->all())->toBe(['First text.', 'Second text.']);
});

it('keeps a separate version for edits by someone else, or by a sync', function () {
    [$user, $issue, $project] = historyTicket();
    $other = member($project, ProjectLevel::Write);

    editDescription($user, $issue, 'Second text.');
    editDescription($other, $issue->refresh(), 'Third text.');
    auth()->forgetGuards();
    $issue->refresh()->update(['description' => 'From Azure.']);

    expect($issue->descriptionRevisions()->orderBy('id')->pluck('description')->all())
        ->toBe(['First text.', 'Second text.', 'Third text.']);
});

it('keeps the current text before Claude\'s rewrite, even right after typing', function () {
    [$user, $issue] = historyTicket();
    editDescription($user, $issue, 'Typed just now.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/description-revisions", ['reason' => 'before_improve'])->assertCreated();
    editDescription($user, $issue->refresh(), '## Goal');

    expect($issue->descriptionRevisions()->orderBy('id')->get(['description', 'reason'])->toArray())->toBe([
        ['description' => 'First text.', 'reason' => null],
        ['description' => 'Typed just now.', 'reason' => 'before_improve'],
    ]);
});

it('keeps the text before accepted answers are added', function () {
    [$user, $issue] = historyTicket();

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/description-revisions", ['reason' => 'before_answers'])->assertCreated();

    expect($issue->descriptionRevisions()->latest('id')->value('reason'))->toBe('before_answers');
});

it('refuses to keep a version for readers, or with an unknown reason', function () {
    [$user, $issue, $project] = historyTicket();

    $this->actingAs(member($project, ProjectLevel::Read))->postJson("/issues/{$issue->identifier}/description-revisions", ['reason' => 'before_improve'])->assertForbidden();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/description-revisions", ['reason' => 'whatever'])->assertUnprocessable();

    expect($issue->descriptionRevisions()->count())->toBe(0);
});

it('lists the versions on the ticket page, newest first', function () {
    [$user, $issue] = historyTicket();
    editDescription($user, $issue, 'Second text.');
    $issue->descriptionRevisions()->create(['description' => 'Second text.', 'reason' => IssueDescriptionRevision::BEFORE_RESTORE, 'user_id' => $user->id]);

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('descriptionRevisions', 2)
        ->where('descriptionRevisions.0.reason', 'before_restore')
        ->where('descriptionRevisions.1.description', 'First text.')
        ->where('descriptionRevisions.1.user', $user->name));
});
