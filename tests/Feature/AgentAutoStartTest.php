<?php

declare(strict_types=1);

use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\ProjectLevel;
use App\Models\Issue;
use App\Models\Project;
use App\Support\RelatedTickets;
use Illuminate\Support\Facades\Http;

/**
 * A ticket whose current check says it can start.
 */
function startableTicket(Project $project, array $attributes = []): Issue
{
    $issue = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, ...$attributes]);
    $issue->forceFill(['readiness' => [
        'ready' => true, 'can_start' => true, 'score' => 100, 'summary' => 'Clear.', 'missing' => [], 'questions' => [],
        'fingerprint' => $issue->readinessFingerprint(), 'related' => RelatedTickets::fingerprint($issue),
        'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    return $issue;
}

/** The tickets Claude was started on, in order. */
function autoStarted(Project $project): array
{
    return Issue::query()->where('project_id', $project->id)
        ->whereHas('activities', fn ($query) => $query->where('type', 'agent_started'))
        ->get()
        ->sortBy(fn (Issue $issue): int => $issue->activities()->where('type', 'agent_started')->min('id'))
        ->pluck('identifier')->values()->all();
}

it('lets someone who may edit the project switch it on, and starts runs in their name', function () {
    [$user, $project] = agentProject();

    $this->actingAs($user)->put('/projects/AGT/agent-auto-start', ['enabled' => true, 'max_running' => 3])->assertRedirect();

    expect($project->refresh()->only(['agent_auto_start', 'agent_auto_start_by', 'agent_max_running']))
        ->toBe(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id, 'agent_max_running' => 3]);

    $this->actingAs($user)->put('/projects/AGT/agent-auto-start', ['enabled' => false])->assertRedirect();
    expect($project->refresh()->agent_auto_start)->toBeFalse();
});

it('refuses people who may not edit the project, and projects without the agent', function () {
    [, $project] = agentProject();
    $reader = member($project, ProjectLevel::Read);

    $this->actingAs($reader)->put('/projects/AGT/agent-auto-start', ['enabled' => true])->assertForbidden();

    config()->set('services.github.agent_token', '');
    [$owner] = [$project->organization->members()->first()];
    $this->actingAs($owner)->put('/projects/AGT/agent-auto-start', ['enabled' => true])->assertForbidden();
});

it('validates how many may run at once', function (mixed $max) {
    [$user] = agentProject();

    $this->actingAs($user)->put('/projects/AGT/agent-auto-start', ['enabled' => true, 'max_running' => $max])->assertSessionHasErrors('max_running');
})->with([[0], [6], ['many']]);

it('starts the most urgent tickets that can start, up to the limit, and leaves the rest', function () {
    [$user, $project, $backlog] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id, 'agent_max_running' => 2])->save();
    $low = startableTicket($project, ['priority' => IssuePriority::Low]);
    $urgent = startableTicket($project, ['priority' => IssuePriority::Urgent]);
    $high = startableTicket($project, ['priority' => IssuePriority::High]);
    fakeGitHubActions();

    $this->artisan('agents:start-ready')->assertSuccessful();

    expect(autoStarted($project))->toBe([$urgent->identifier, $high->identifier])
        ->and($low->refresh()->status)->toBe(IssueStatus::Backlog);
});

it('counts the tickets Claude is building against the limit', function () {
    [$user, $project] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id, 'agent_max_running' => 1])->save();
    $building = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::InProgress]);
    $building->recordActivity('agent_started', ['url' => 'https://github.com/x/runs/1', 'run_id' => 1, 'repository' => 'ezomic/tracker'], $user->id);
    startableTicket($project);
    Http::fake();

    $this->artisan('agents:start-ready')->assertSuccessful();

    expect(autoStarted($project))->toBe([$building->identifier]);
    Http::assertNothingSent();
});

it('skips tickets that changed since their check, that wait on another, or that cannot start', function () {
    [$user, $project] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id, 'agent_max_running' => 5])->save();
    $changed = startableTicket($project);
    $changed->forceFill(['description' => 'Edited after the check.'])->saveQuietly();
    $blocker = Issue::factory()->create(['project_id' => $project->id]);
    $waiting = startableTicket($project);
    $waiting->links()->create(['related_issue_id' => $blocker->id, 'relation' => 'blocked_by']);
    $unclear = startableTicket($project);
    $unclear->forceFill(['readiness' => [...$unclear->readiness, 'can_start' => false, 'ready' => false]])->saveQuietly();
    Http::fake();

    $this->artisan('agents:start-ready')->assertSuccessful();

    expect(autoStarted($project))->toBe([]);
});

it('does nothing in projects that did not switch it on', function () {
    [, $project] = agentProject();
    startableTicket($project);
    Http::fake();

    $this->artisan('agents:start-ready')->assertSuccessful();

    Http::assertNothingSent();
});

it('switches itself off once whoever switched it on may no longer start Claude', function () {
    [$user, $project] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id])->save();
    startableTicket($project);
    $project->members()->detach($user->id);
    $project->organization->members()->detach($user->id);
    Http::fake();

    $this->artisan('agents:start-ready')->assertSuccessful();

    expect($project->refresh()->agent_auto_start)->toBeFalse();
    Http::assertNothingSent();
});

it('shows the switch on the board', function () {
    [$user, $project] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_max_running' => 3])->save();

    $this->actingAs($user)->get('/AGT/board')->assertInertia(fn ($page) => $page
        ->where('agent.autoStart', ['enabled' => true, 'maxRunning' => 3]));
});
