<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Note;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/**
 * An organization with Claude allowed, one project with Claude on and one left at the default.
 *
 * @return array{0: User, 1: Project, 2: Project}
 */
function claudeProjects(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $on = projectInOrganization($organization, $user, ['key' => 'ON', 'claude_enabled' => true]);
    $off = projectInOrganization($organization, $user, ['key' => 'OFF']);

    return [$user, $on, $off];
}

it('starts off for a project', function () {
    expect(Project::factory()->create()->refresh()->claude_enabled)->toBeFalse();
});

it('refuses every Claude feature in a project that has it off', function () {
    [$user, , $off] = claudeProjects();
    $issue = Issue::factory()->create(['project_id' => $off->id]);
    $note = Note::query()->create(['project_id' => $off->id, 'user_id' => $user->id, 'title' => 'Notes', 'body' => 'Text']);
    $this->actingAs($user);

    $this->postJson("/issues/{$issue->identifier}/readiness")->assertForbidden();
    $this->postJson("/issues/{$issue->identifier}/improve")->assertForbidden();
    $this->postJson('/issues/draft', ['project_id' => $off->id, 'text' => 'Export to PDF'])->assertForbidden();
    $this->postJson("/OFF/notes/{$note->id}/tickets/draft")->assertForbidden();
    $this->put('/projects/OFF/readiness-auto', ['enabled' => true])->assertForbidden();
});

it('hides the Claude controls in a project that has it off', function () {
    [$user, $on, $off] = claudeProjects();
    $issue = Issue::factory()->create(['project_id' => $off->id]);
    $this->actingAs($user);

    $this->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page->where('canCheckReadiness', false));
    $this->get('/OFF/board')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readinessAuto', null)
        ->where('currentOrganization.claudeProjectIds', [$on->id]));
    $this->get('/ON/board')->assertInertia(fn (AssertableInertia $page) => $page->where('readinessAuto.enabled', false));
});

it('shares no Claude projects while the organization has Claude off', function () {
    [$user, $on] = claudeProjects();
    $on->organization->forceFill(['ai_drafting_enabled' => false])->save();

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('currentOrganization.claudeProjectIds', []));
});

it('queues no automatic check in a project that has Claude off', function () {
    [, , $off] = claudeProjects();
    $off->forceFill(['readiness_auto' => true])->save();
    Queue::fake();

    Issue::factory()->create(['project_id' => $off->id]);

    Queue::assertNotPushed(CheckIssueReadinessJob::class);
});

it('lets a project admin turn it on and off, and keeps it when the field is left out', function () {
    [$user, , $off] = claudeProjects();

    $this->actingAs($user)->patch("/projects/{$off->id}", ['name' => 'Off', 'key' => 'OFF', 'claude_enabled' => '1'])->assertSessionHasNoErrors();
    expect($off->refresh()->claude_enabled)->toBeTrue();

    $this->actingAs($user)->patch("/projects/{$off->id}", ['name' => 'Off', 'key' => 'OFF'])->assertSessionHasNoErrors();
    expect($off->refresh()->claude_enabled)->toBeTrue();

    $this->actingAs($user)->patch("/projects/{$off->id}", ['name' => 'Off', 'key' => 'OFF', 'claude_enabled' => '0'])->assertSessionHasNoErrors();
    expect($off->refresh()->claude_enabled)->toBeFalse();
});

it('refuses members who cannot manage the project', function () {
    [, , $off] = claudeProjects();

    $this->actingAs(member($off, ProjectLevel::Write))->patch("/projects/{$off->id}", ['name' => 'Off', 'key' => 'OFF', 'claude_enabled' => '1'])->assertForbidden();

    expect($off->refresh()->claude_enabled)->toBeFalse();
});
