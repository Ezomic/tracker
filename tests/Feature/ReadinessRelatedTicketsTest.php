<?php

declare(strict_types=1);

use App\Actions\CheckIssueReadinessAction;
use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Support\RelatedTickets;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeReadinessChecker;

/**
 * A project with automatic readiness checks on, its owner, and a ticket that
 * waits on another one (linked as blocked by it).
 *
 * @return array{0: User, 1: Project, 2: Issue, 3: Issue}
 */
function waitingProject(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => 'PB', 'claude_enabled' => true]);
    $blocker = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-30', 'title' => 'Load categories', 'status' => IssueStatus::InProgress]);
    $waiting = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-31', 'title' => 'Pick a category', 'description' => 'Builds on the categories.']);
    $waiting->links()->create(['related_issue_id' => $blocker->id, 'relation' => IssueRelation::BlockedBy]);
    // Switched on after the tickets exist, so filing them starts no quiet period.
    $project->forceFill(['readiness_auto' => true])->save();

    return [$user, $project, $waiting, $blocker];
}

function relatedChecker(bool $ready = false): FakeReadinessChecker
{
    $checker = new FakeReadinessChecker([
        'criteria' => readinessCriteria('met', $ready ? [] : ['buildable' => 'missing']),
        'summary' => $ready ? 'Clear.' : 'Build PB-30 first.',
        'missing' => [],
        'questions' => [],
    ]);
    app()->instance(ReadinessChecker::class, $checker);

    return $checker;
}

function checkNow(Issue $issue): void
{
    app(CheckIssueReadinessAction::class)->handle($issue->fresh(), null);
}

it('tells Claude the status of linked and named tickets', function () {
    [, $project, $waiting, $blocker] = waitingProject();
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-40', 'title' => 'Named in a comment', 'status' => IssueStatus::Done]);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-41', 'title' => 'Not mentioned']);
    $waiting->forceFill(['description' => 'Builds on PB-30. Not PB-3, and PB-99 does not exist.'])->saveQuietly();
    Comment::factory()->create(['issue_id' => $waiting->id, 'body' => 'See PB-40 and PB-31 itself.']);
    $checker = relatedChecker();

    checkNow($waiting);

    expect($checker->tickets[0])->toContain("## Related tickets\n\n- PB-30 Load categories: in_progress (blocked by)\n- PB-40 Named in a comment: done")
        ->not->toContain('PB-41')
        ->not->toContain('- PB-31');
});

it('leaves the section out when nothing is related', function () {
    [, $project] = waitingProject();
    $lonely = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Alone', 'description' => 'Nothing else.']);
    $checker = relatedChecker();

    checkNow($lonely);

    expect($checker->tickets[0])->not->toContain('Related tickets');
});

it('never lists a ticket from another organization', function () {
    [, , $waiting] = waitingProject();
    [$other, $owner] = organizationWith(OrganizationRole::Owner);
    $foreign = projectInOrganization($other, $owner, ['key' => 'XO']);
    Issue::factory()->create(['project_id' => $foreign->id, 'identifier' => 'XO-1', 'title' => 'Secret']);
    $waiting->forceFill(['description' => 'Like XO-1.'])->saveQuietly();
    $checker = relatedChecker();

    checkNow($waiting);

    expect($checker->tickets[0])->not->toContain('Secret');
});

it('lists only its own project for a project outside any organization', function () {
    $project = Project::factory()->create(['key' => 'SOLO', 'organization_id' => null]);
    $loose = Project::factory()->create(['key' => 'LOOSE', 'organization_id' => null]);
    Issue::factory()->create(['project_id' => $loose->id, 'identifier' => 'LOOSE-1', 'title' => 'Elsewhere']);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'SOLO-2', 'title' => 'Sibling']);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'SOLO-1', 'description' => 'Needs SOLO-2 and LOOSE-1.']);

    expect(RelatedTickets::section($issue))->toBe("## Related tickets\n\n- SOLO-2 Sibling: backlog");
});

it('checks a waiting ticket again when the ticket it waits on is done', function () {
    [, $project, $waiting, $blocker] = waitingProject();
    $named = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-32', 'description' => 'After PB-30 lands.']);
    $prefix = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-33', 'description' => 'Unrelated PB-300.']);
    $ready = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-34', 'description' => 'Also PB-30.']);
    $unchecked = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-35', 'description' => 'PB-30 too.']);
    $closed = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-36', 'description' => 'PB-30 as well.', 'status' => IssueStatus::Done]);
    relatedChecker();
    foreach ([$waiting, $named, $prefix, $closed] as $issue) {
        checkNow($issue);
    }
    relatedChecker(ready: true);
    checkNow($ready);
    Queue::fake();

    $blocker->forceFill(['status' => IssueStatus::Done])->save();

    $queued = Queue::pushedJobs()[CheckIssueReadinessJob::class] ?? [];
    expect(collect($queued)->map(fn (array $job) => $job['job']->issue->identifier)->sort()->values()->all())->toBe(['PB-31', 'PB-32']);
});

it('checks a waiting ticket named in a comment', function () {
    [, $project, , $blocker] = waitingProject();
    $commented = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-37']);
    Comment::factory()->create(['issue_id' => $commented->id, 'body' => 'Waits for PB-30.']);
    relatedChecker();
    checkNow($commented);
    Queue::fake();

    $blocker->forceFill(['status' => IssueStatus::Done])->save();

    Queue::assertPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($commented));
});

it('queues nothing when automatic checks are off', function () {
    [, $project, $waiting, $blocker] = waitingProject();
    relatedChecker();
    checkNow($waiting);
    $project->forceFill(['readiness_auto' => false])->save();
    Queue::fake();

    $blocker->forceFill(['status' => IssueStatus::Done])->save();

    Queue::assertNotPushed(CheckIssueReadinessJob::class);
});

it('queues nothing for an edit that leaves the status alone', function () {
    [, , $waiting, $blocker] = waitingProject();
    relatedChecker();
    checkNow($waiting);
    Queue::fake();

    $blocker->forceFill(['priority' => 'high'])->save();

    Queue::assertNotPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($waiting));
});

it('runs the queued check when only a related ticket changed, and skips it when nothing did', function () {
    [, , $waiting, $blocker] = waitingProject();
    relatedChecker();
    checkNow($waiting);
    $checker = relatedChecker(ready: true);

    app()->call([new CheckIssueReadinessJob($waiting, 0), 'handle']);
    expect($checker->tickets)->toBe([]);

    $blocker->forceFill(['status' => IssueStatus::Done])->saveQuietly();
    app()->call([new CheckIssueReadinessJob($waiting, 0), 'handle']);

    expect($checker->tickets)->toHaveCount(1)
        ->and($checker->tickets[0])->toContain('- PB-30 Load categories: done (blocked by)')
        ->and($waiting->fresh()->readiness['ready'])->toBeTrue();
});

it('marks the check stale once a related ticket changed', function () {
    [$user, , $waiting, $blocker] = waitingProject();
    relatedChecker();
    checkNow($waiting);

    expect($waiting->fresh()->readinessOutdated())->toBeFalse();

    $blocker->forceFill(['status' => IssueStatus::Done])->saveQuietly();

    expect($waiting->fresh()->readinessOutdated())->toBeTrue();
    $this->actingAs($user)->get('/issues/PB-31')->assertInertia(fn ($page) => $page->where('readiness.stale', true));
});

it('compares only the ticket for a check from before related tickets were read', function () {
    [, , $waiting, $blocker] = waitingProject();
    relatedChecker();
    checkNow($waiting);
    $readiness = $waiting->fresh()->readiness;
    unset($readiness['related']);
    $waiting->forceFill(['readiness' => $readiness])->saveQuietly();

    $blocker->forceFill(['status' => IssueStatus::Done])->saveQuietly();

    expect($waiting->fresh()->readinessOutdated())->toBeFalse();
});

it('still runs a queued check from before related tickets were read', function () {
    [, , $waiting] = waitingProject();
    relatedChecker();
    checkNow($waiting);
    $readiness = $waiting->fresh()->readiness;
    unset($readiness['related']);
    $waiting->forceFill(['readiness' => $readiness])->saveQuietly();
    $checker = relatedChecker(ready: true);

    expect($waiting->fresh()->readinessCurrent())->toBeFalse();
    app()->call([new CheckIssueReadinessJob($waiting, 0), 'handle']);

    expect($checker->tickets)->toHaveCount(1);
});

it('is neither outdated nor current without a check', function () {
    [, , $waiting] = waitingProject();

    expect($waiting->readinessOutdated())->toBeFalse()
        ->and($waiting->readinessCurrent())->toBeFalse();
});
