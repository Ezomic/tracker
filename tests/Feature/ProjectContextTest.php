<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Note;
use App\Models\Project;
use App\Models\User;
use App\Services\Planning\TicketPlanner;
use App\Services\Readiness\ReadinessChecker;
use App\Support\TicketText;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeReadinessChecker;
use Tests\Fakes\FakeTicketPlanner;

/**
 * @return array{0: User, 1: Project, 2: Issue}
 */
function contextProject(?string $context = 'Roles: Beheerder may do everything.'): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => 'CTX', 'claude_enabled' => true, 'claude_context' => $context]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export to PDF', 'description' => 'Add an export button.']);

    return [$user, $project, $issue];
}

it('closes the ticket text with the project context, and leaves it out when blank', function () {
    [, $project, $issue] = contextProject();

    expect(TicketText::for($issue))->toEndWith("## Project context (shared facts for every ticket in this project)\n\nRoles: Beheerder may do everything.");

    $project->forceFill(['claude_context' => "  \n "])->save();

    expect(TicketText::for($issue->refresh()))->not->toContain('Project context');
});

it('sends the project context with a readiness check', function () {
    [$user, , $issue] = contextProject();
    $checker = new FakeReadinessChecker(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);
    app()->instance(ReadinessChecker::class, $checker);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($checker->tickets[0])->toContain('Export to PDF')->toContain('Roles: Beheerder may do everything.');
});

it('sends the project context with a note to draft tickets from', function () {
    [$user, $project, $issue] = contextProject();
    $note = Note::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'title' => 'Meeting', 'body' => '- Export to CSV']);
    $planner = new FakeTicketPlanner([]);
    app()->instance(TicketPlanner::class, $planner);

    $this->actingAs($user)->postJson("/CTX/notes/{$note->id}/tickets/draft")->assertOk();

    expect($planner->calls[0]['context'])->toBe(
        "Epics:\n(none)\n\nOpen tickets:\n- {$issue->identifier}: Export to PDF\n\n"
        ."## Project context (shared facts for every ticket in this project)\n\nRoles: Beheerder may do everything."
    );
});

it('keeps at most 20 drafted tickets and fills what Claude left out or got wrong', function () {
    [$user, $project, $issue] = contextProject(null);
    $note = Note::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'title' => 'Meeting', 'body' => 'Lots.']);
    $proposals = array_map(fn (int $n): array => ['title' => "Ticket {$n}"], range(1, 21));
    $proposals[0] = ['title' => 'First', 'description' => "  Padded.  \n", 'type' => 'bug', 'priority' => 7, 'epic' => $issue->identifier, 'duplicate_of' => [$issue->identifier]];
    app()->instance(TicketPlanner::class, $planner = new FakeTicketPlanner($proposals));

    $tickets = $this->actingAs($user)->postJson("/CTX/notes/{$note->id}/tickets/draft")->assertOk()->json('tickets');

    expect($tickets)->toHaveCount(20)
        ->and($tickets[0])->toBe(['title' => 'First', 'description' => 'Padded.', 'type' => 'feature', 'priority' => 'none', 'parent_id' => null, 'epic' => null, 'duplicate_of' => null])
        ->and($tickets[19]['title'])->toBe('Ticket 20')
        ->and($planner->calls[0]['context'])->toBe("Epics:\n(none)\n\nOpen tickets:\n- {$issue->identifier}: Export to PDF");
});

it('marks an earlier check as outdated when the project context changes', function () {
    [, $project, $issue] = contextProject();
    $before = $issue->readinessFingerprint();

    $project->forceFill(['claude_context' => 'Roles: only admins export.'])->save();

    // Fetched in a list without their project: a lazy load there is refused outside production.
    Issue::factory()->create(['project_id' => $project->id]);
    $fetched = Issue::query()->where('project_id', $project->id)->orderBy('id')->get()->first();

    expect($fetched?->readinessFingerprint())->not->toBe($before);
});

it('checks the open tickets again when the context changes on a board that checks automatically', function () {
    [$user, $project, $issue] = contextProject();
    $project->forceFill(['readiness_auto' => true])->save();
    Queue::fake();

    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => $project->name, 'claude_context' => 'Roles: only admins export.'])->assertSessionHasNoErrors();

    expect($project->refresh()->claude_context)->toBe('Roles: only admins export.');
    Queue::assertPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($issue));
});

it('queues nothing when the context is unchanged or the board does not check automatically', function () {
    [$user, $project] = contextProject();
    Queue::fake();

    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => $project->name, 'claude_context' => 'Roles: only admins export.']);
    $project->forceFill(['readiness_auto' => true])->save();
    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => $project->name, 'claude_context' => 'Roles: only admins export.']);
    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => 'Renamed']);

    expect($project->refresh()->claude_context)->toBe('Roles: only admins export.');
    Queue::assertNothingPushed();
});

it('limits the context to 20000 characters and lets only project admins change it', function () {
    [$user, $project] = contextProject();

    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => $project->name, 'claude_context' => str_repeat('a', 20001)])
        ->assertSessionHasErrors('claude_context');
    $this->actingAs(member($project, ProjectLevel::Write))->patch("/projects/{$project->id}", ['name' => $project->name, 'claude_context' => 'Changed'])
        ->assertForbidden();

    expect($project->refresh()->claude_context)->toBe('Roles: Beheerder may do everything.');
});
