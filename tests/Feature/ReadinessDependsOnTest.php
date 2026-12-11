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
 * A check with one gap per ticket named as the one it waits on.
 *
 * @param  list<mixed>  $dependsOn  what the check names, as Claude wrote it
 */
function checkDependingOn(Issue $issue, array $dependsOn, string $rating = 'missing'): void
{
    app()->instance(ReadinessChecker::class, new FakeReadinessChecker([
        'criteria' => readinessCriteria('met', ['buildable' => $rating]),
        'summary' => 'Cannot be built until PB-41 and PB-42 exist.',
        'gaps' => array_map(fn (mixed $identifier): array => [
            'criterion' => 'buildable', 'problem' => 'Waits on another ticket.', 'question' => '', 'suggestion' => '',
            'kind' => 'technical', 'repository' => '', 'waits_on' => $identifier,
        ], $dependsOn),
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

    checkDependingOn($issue, ['PB-99', 'PB-43', 'XO-1', 'the login page', 42, null, '', 'PB-41']);

    expect($issue->fresh()->readiness['depends_on'])->toBe(['PB-41']);
});

it('stores no dependencies when the check sends none', function (mixed $dependsOn) {
    [, , $issue] = dependingTicket();

    checkDependingOn($issue, $dependsOn);

    expect($issue->fresh()->readiness['depends_on'])->toBe([]);
})->with([[[]], [['']], [[null]]]);

it('links each open ticket it waits on as a blocker by itself, and keeps it from starting until those are done', function () {
    [, $project, $issue] = dependingTicket();
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-45', 'status' => IssueStatus::Done]);

    checkDependingOn($issue, ['PB-41', 'PB-42', 'PB-45'], 'partial');

    $issue = $issue->fresh();
    expect($issue->openBlockers()->pluck('identifier')->sort()->values()->all())->toBe(['PB-41', 'PB-42'])
        ->and(IssueLink::query()->where('issue_id', $issue->id)->where('relation', IssueRelation::BlockedBy)->count())->toBe(2)
        ->and($issue->readiness['can_start'])->toBeFalse()
        ->and($issue->readiness['ready'])->toBeFalse();

    Issue::query()->whereIn('identifier', ['PB-41', 'PB-42'])->update(['status' => IssueStatus::Done]);
    checkDependingOn($issue, ['PB-41', 'PB-42'], 'met');

    expect($issue->fresh()->readiness)->toMatchArray(['can_start' => true, 'ready' => true]);
});

it('does not link again a blocker a person removed while the checks keep naming it', function () {
    [$user, , $issue] = dependingTicket();
    checkDependingOn($issue, ['PB-41']);
    $link = $issue->links()->where('relation', IssueRelation::BlockedBy)->sole();

    $this->actingAs($user)->delete("/issues/PB-43/links/{$link->id}")->assertRedirect();
    checkDependingOn($issue, ['PB-41']);

    expect($issue->fresh()->openBlockers()->count())->toBe(0);
    $this->get('/issues/PB-43')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.blockerSuggestions', [['identifier' => 'PB-41', 'title' => 'Company accounts']]));
});

it('logs the link it made on the ticket without a person', function () {
    [, , $issue] = dependingTicket();

    checkDependingOn($issue, ['PB-41']);

    expect($issue->activities()->where('type', 'linked')->sole()->data)->toBe(['relation' => 'blocked_by', 'issue' => 'PB-41']);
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
