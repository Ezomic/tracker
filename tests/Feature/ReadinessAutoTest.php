<?php

declare(strict_types=1);

use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Support\ReadinessBudget;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeReadinessChecker;

/**
 * A project in an organization with Claude on, its admin, and one open ticket.
 *
 * @return array{0: User, 1: Project, 2: Issue}
 */
function autoReadinessProject(bool $on = false): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => 'AUTO', 'claude_enabled' => true]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export to PDF']);
    $project->forceFill(['readiness_auto' => $on])->save();

    return [$user, $project, $issue];
}

function autoChecker(): FakeReadinessChecker
{
    $checker = new FakeReadinessChecker(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);
    app()->instance(ReadinessChecker::class, $checker);

    return $checker;
}

function runReadinessJob(Issue $issue): void
{
    app()->call([new CheckIssueReadinessJob($issue), 'handle']);
}

it('lets a project admin switch it on, which queues a check for every open ticket', function () {
    [$user, $project, $open] = autoReadinessProject();
    $done = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Done]);
    $archived = Issue::factory()->create(['project_id' => $project->id, 'archived_at' => now()]);
    Queue::fake();

    $this->actingAs($user)->put('/projects/AUTO/readiness-auto', ['enabled' => true])->assertRedirect();

    expect($project->refresh()->readiness_auto)->toBeTrue();
    Queue::assertPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($open));
    Queue::assertNotPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($done) || $job->issue->is($archived));
});

it('switches off without queueing anything', function () {
    [$user, $project] = autoReadinessProject(on: true);
    Queue::fake();

    $this->actingAs($user)->put('/projects/AUTO/readiness-auto', ['enabled' => false])->assertRedirect();

    expect($project->refresh()->readiness_auto)->toBeFalse();
    Queue::assertNothingPushed();
});

it('refuses members who cannot manage the project, and organizations without Claude', function () {
    [, $project] = autoReadinessProject();
    $writer = member($project, ProjectLevel::Write);

    $this->actingAs($writer)->put('/projects/AUTO/readiness-auto', ['enabled' => true])->assertForbidden();

    $project->organization->forceFill(['ai_drafting_enabled' => false])->save();
    $admin = member($project, ProjectLevel::Admin);
    $this->actingAs($admin)->put('/projects/AUTO/readiness-auto', ['enabled' => true])->assertForbidden();

    expect($project->refresh()->readiness_auto)->toBeFalse();
});

it('queues a check when the title, description or comments change, only while it is on', function () {
    [$user, $project, $edited] = autoReadinessProject(on: true);
    $commented = Issue::factory()->create(['project_id' => $project->id]);
    $later = Issue::factory()->create(['project_id' => $project->id]);
    Queue::fake();

    $edited->update(['description' => 'With a header row.']);
    $commented->comments()->create(['user_id' => $user->id, 'body' => 'A4 please.']);
    $project->forceFill(['readiness_auto' => false])->save();
    $later->update(['title' => 'Export to PDF and CSV']);

    Queue::assertPushed(CheckIssueReadinessJob::class, 2);
    Queue::assertPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($edited));
    Queue::assertPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($commented));
});

it('does not queue a check for a priority change', function () {
    [, , $issue] = autoReadinessProject(on: true);
    Queue::fake();

    $issue->update(['priority' => 'high']);

    Queue::assertNotPushed(CheckIssueReadinessJob::class);
});

it('checks a quiet ticket without putting it on the timeline', function () {
    [, , $issue] = autoReadinessProject(on: true);
    $checker = autoChecker();

    runReadinessJob($issue);

    expect($checker->tickets)->toHaveCount(1)
        ->and($issue->refresh()->readiness['ready'])->toBeTrue()
        ->and($issue->readiness['checked_by'])->toBeNull()
        ->and($issue->activities()->where('type', 'readiness_checked')->exists())->toBeFalse();
});

it('skips a ticket whose check is up to date, or that was edited in the last minutes', function () {
    [, , $issue] = autoReadinessProject(on: true);
    $checker = autoChecker();
    runReadinessJob($issue);

    runReadinessJob($issue->refresh());
    expect($checker->tickets)->toHaveCount(1);

    $issue->forceFill(['title' => 'Export to PDF, landscape'])->saveQuietly();
    CheckIssueReadinessJob::touched($issue);
    runReadinessJob($issue);
    expect($checker->tickets)->toHaveCount(1);

    $this->travel(CheckIssueReadinessJob::QUIET_SECONDS + 1)->seconds();
    runReadinessJob($issue);
    expect($checker->tickets)->toHaveCount(2);
});

it('skips done tickets and projects that switched it off', function () {
    [, $project, $issue] = autoReadinessProject(on: true);
    $checker = autoChecker();

    $issue->forceFill(['status' => IssueStatus::Done])->saveQuietly();
    runReadinessJob($issue);

    $other = Issue::factory()->create(['project_id' => $project->id]);
    $project->forceFill(['readiness_auto' => false])->save();
    runReadinessJob($other);

    expect($checker->tickets)->toBe([]);
});

it('stops for the day once the budget is spent, and the board says so', function () {
    [$user, $project, $issue] = autoReadinessProject(on: true);
    $checker = autoChecker();
    foreach (range(1, ReadinessBudget::DAILY_LIMIT) as $ignored) {
        ReadinessBudget::take($project);
    }

    runReadinessJob($issue);

    expect($checker->tickets)->toBe([]);
    $this->actingAs($user)->get('/AUTO/board')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readinessAuto', ['enabled' => true, 'canToggle' => true, 'paused' => true]));
});

it('shows the switch and each card\'s verdict on the project board', function () {
    [$user, , $issue] = autoReadinessProject();
    autoChecker();
    $issue->forceFill(['readiness' => [...notReadyVerdict(), 'fingerprint' => 'x']])->saveQuietly();

    $this->actingAs($user)->get('/AUTO/board')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readinessAuto', ['enabled' => false, 'canToggle' => true, 'paused' => false])
        ->where('issues.0.ready', false));
});

it('hides the switch when the organization has Claude off', function () {
    [$user, $project] = autoReadinessProject();
    $project->organization->forceFill(['ai_drafting_enabled' => false])->save();

    $this->actingAs($user)->get('/AUTO/board')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readinessAuto', null));
});

/**
 * @return array<string, mixed>
 */
function notReadyVerdict(): array
{
    return [
        'ready' => false,
        'summary' => 'Unclear.',
        'missing' => [],
        'questions' => [],
        'checked_at' => now()->toIso8601String(),
        'checked_by' => null,
        'posted' => false,
    ];
}
