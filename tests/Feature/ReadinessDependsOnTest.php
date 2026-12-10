<?php

declare(strict_types=1);

use App\Actions\CheckIssueReadinessAction;
use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\Project;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeReadinessChecker;

/**
 * A ticket (PB-43) that builds on two others (PB-41, PB-42) without links to
 * them, and the owner who can edit it.
 *
 * @return array{0: User, 1: Project, 2: Issue}
 */
function dependingTicket(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => 'PB', 'claude_enabled' => true]);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-41', 'title' => 'Company accounts']);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-42', 'title' => 'Memberships']);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-43', 'title' => 'Invite an employee', 'description' => 'Needs accounts and memberships.']);

    return [$user, $project, $issue];
}

/**
 * @param  mixed  $dependsOn  what the check names, as Claude wrote it
 */
function checkDependingOn(Issue $issue, mixed $dependsOn): void
{
    app()->instance(ReadinessChecker::class, new FakeReadinessChecker([
        'criteria' => readinessCriteria('met', ['buildable' => 'missing']),
        'summary' => 'Cannot be built until PB-41 and PB-42 exist.',
        'missing' => [],
        'questions' => [],
        'depends_on' => $dependsOn,
    ]));

    app(CheckIssueReadinessAction::class)->handle($issue->fresh(), null);
}

it('keeps the tickets the check says this one depends on, spelled as the project spells them', function () {
    [, , $issue] = dependingTicket();

    checkDependingOn($issue, [' pb-41 ', 'PB-42', 'PB-41']);

    expect($issue->fresh()->readiness['depends_on'])->toBe(['PB-41', 'PB-42']);
});

it('drops tickets that do not exist, the ticket itself, other projects and anything that is not an identifier', function () {
    [$user, $project, $issue] = dependingTicket();
    $other = projectInOrganization($project->organization, $user, ['key' => 'XO']);
    Issue::factory()->create(['project_id' => $other->id, 'identifier' => 'XO-1']);

    checkDependingOn($issue, ['PB-99', 'PB-43', 'XO-1', 'the login page', 42, null, 'PB-41']);

    expect($issue->fresh()->readiness['depends_on'])->toBe(['PB-41']);
});

it('stores no dependencies when the check sends none', function (mixed $dependsOn) {
    [, , $issue] = dependingTicket();

    checkDependingOn($issue, $dependsOn);

    expect($issue->fresh()->readiness['depends_on'])->toBe([]);
})->with([[null], ['PB-41'], [[]]]);

it('never links anything by itself', function () {
    [, , $issue] = dependingTicket();

    checkDependingOn($issue, ['PB-41', 'PB-42']);

    expect(IssueLink::query()->count())->toBe(0);
});

it('suggests each dependency that is not linked yet as a blocker on the ticket page', function () {
    [$user, $project, $issue] = dependingTicket();
    checkDependingOn($issue, ['PB-41', 'PB-42']);

    $this->actingAs($user)->get('/issues/PB-43')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.blockerSuggestions', [
            ['identifier' => 'PB-41', 'title' => 'Company accounts'],
            ['identifier' => 'PB-42', 'title' => 'Memberships'],
        ]));
});

it('leaves out dependencies that are already linked, done, archived or gone', function () {
    [$user, $project, $issue] = dependingTicket();
    $linked = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-44']);
    $issue->links()->create(['related_issue_id' => $linked->id, 'relation' => IssueRelation::RelatesTo]);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-45', 'status' => IssueStatus::Done]);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-46', 'archived_at' => now()]);
    $gone = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-47']);
    checkDependingOn($issue, ['PB-41', 'PB-44', 'PB-45', 'PB-46', 'PB-47']);
    $gone->delete();

    $this->actingAs($user)->get('/issues/PB-43')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.blockerSuggestions', [['identifier' => 'PB-41', 'title' => 'Company accounts']]));
});

it('suggests nothing for a check from before dependencies existed', function () {
    [$user, , $issue] = dependingTicket();
    checkDependingOn($issue, ['PB-41']);
    $readiness = $issue->fresh()->readiness;
    unset($readiness['depends_on']);
    $issue->forceFill(['readiness' => $readiness])->saveQuietly();

    $this->actingAs($user)->get('/issues/PB-43')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.blockerSuggestions', []));
});

it('turns a suggestion into a blocked by link with one click, after which it is no longer suggested', function () {
    [$user, , $issue] = dependingTicket();
    checkDependingOn($issue, ['PB-41', 'PB-42']);

    $this->actingAs($user)->post('/issues/PB-43/links', ['relation' => 'blocked_by', 'issue' => 'PB-41'])->assertRedirect();

    expect($issue->fresh()->openBlockers()->pluck('identifier')->all())->toBe(['PB-41']);
    $this->get('/issues/PB-43')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.blockerSuggestions', [['identifier' => 'PB-42', 'title' => 'Memberships']]));
});
