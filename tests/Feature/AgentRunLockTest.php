<?php

declare(strict_types=1);

use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * A ticket Claude is building in run 7 of Acme/admin, started $minutesAgo.
 *
 * @return array{0: User, 1: Issue}
 */
function buildingTicket(int $minutesAgo = 5): array
{
    config()->set('services.github.agent_token', 'ghp-test');
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user, [
        'key' => 'LOCK',
        'claude_enabled' => true,
        'github_repos' => ['https://github.com/Acme/admin'],
    ]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export', 'description' => 'Export the board.', 'status' => IssueStatus::InProgress]);
    test()->travel(-$minutesAgo)->minutes();
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/Acme/admin/actions/runs/7', 'run_id' => 7, 'repository' => 'acme/admin', 'moved' => false, 'branch' => 'feature/x'], $user->id);
    test()->travelBack();

    return [$user, $issue];
}

function finishBuilding(Issue $issue): void
{
    $issue->recordActivity('agent_finished', ['url' => 'https://github.com/Acme/admin/actions/runs/7', 'run_id' => 7, 'conclusion' => 'success']);
}

/** @return array<string, mixed> */
function issueForm(Issue $issue, array $overrides = []): array
{
    return [
        'title' => $issue->title,
        'type' => $issue->type->value,
        'priority' => $issue->priority->value,
        'description' => $issue->description,
        ...$overrides,
    ];
}

it('tells the ticket page which run is building it', function () {
    [$user, $issue] = buildingTicket();

    $this->actingAs($user)
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page
            ->where('issue.activeAgentRun.url', 'https://github.com/Acme/admin/actions/runs/7')
            ->where('issue.activeAgentRun.repository', 'acme/admin')
            ->has('issue.activeAgentRun.startedAt'));
});

it('has no run building the ticket once it ended, or when it started too long ago to still run', function (bool $finished, int $minutesAgo) {
    [$user, $issue] = buildingTicket($minutesAgo);

    if ($finished) {
        finishBuilding($issue);
    }

    $this->actingAs($user)
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page->where('issue.activeAgentRun', null));
})->with([
    'ended' => [true, 5],
    'started over three hours ago' => [false, 181],
]);

it('keeps the title and description as they are while Claude builds the ticket', function (array $change) {
    [$user, $issue] = buildingTicket();

    $this->actingAs($user)
        ->from("/issues/{$issue->identifier}")
        ->patch("/issues/{$issue->identifier}", issueForm($issue, $change))
        ->assertSessionHasErrors(array_keys($change));

    expect($issue->refresh()->title)->toBe('Export')
        ->and($issue->description)->toBe('Export the board.');
})->with([
    'title' => [['title' => 'Export everything']],
    'description' => [['description' => 'Export the whole board.']],
]);

it('still saves the other fields, and the same title and description, while Claude builds', function () {
    [$user, $issue] = buildingTicket();

    $this->actingAs($user)
        ->patch("/issues/{$issue->identifier}", issueForm($issue, ['priority' => 'high']))
        ->assertSessionHasNoErrors();

    expect($issue->refresh()->priority->value)->toBe('high');
});

it('lets the title and description change again once the run ended', function () {
    [$user, $issue] = buildingTicket();
    finishBuilding($issue);

    $this->actingAs($user)
        ->patch("/issues/{$issue->identifier}", issueForm($issue, ['title' => 'Export everything']))
        ->assertSessionHasNoErrors();

    expect($issue->refresh()->title)->toBe('Export everything');
});

it('keeps the title and description through the API too while Claude builds', function () {
    [$user, $issue] = buildingTicket();

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/issues/{$issue->identifier}", ['description' => 'Changed.'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('description');

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/issues/{$issue->identifier}", ['priority' => 'high'])
        ->assertOk();
});

it('refuses the AI actions that rewrite the ticket while Claude builds it', function (string $path, array $body) {
    [$user, $issue] = buildingTicket();
    Http::fake();

    $this->actingAs($user)
        ->postJson("/issues/{$issue->identifier}/{$path}", $body)
        ->assertConflict()
        ->assertJsonPath('message', __('Claude is building this ticket. Wait until its run has ended.'));

    Http::assertNothingSent();
})->with([
    'improve' => ['improve', []],
    'work answers in' => ['readiness/answers', ['description' => 'Export the board.', 'answers' => [['question' => 'Who?', 'answer' => 'Admins.']]]],
]);

it('does not start a second run while one builds the ticket', function () {
    [$user, $issue] = buildingTicket();
    Http::fake();

    $this->actingAs($user)
        ->from("/issues/{$issue->identifier}")
        ->post("/issues/{$issue->identifier}/agent", ['repository' => 'Acme/admin'])
        ->assertSessionHasErrors(['agent' => __('Claude is building this ticket. Wait until its run has ended.')]);

    Http::assertNothingSent();
});

it('shows the steps of the run that builds the ticket', function () {
    [$user, $issue] = buildingTicket();
    Http::fake(['api.github.com/repos/Acme/admin/actions/runs/7/jobs*' => Http::response(['jobs' => [
        ['name' => 'build', 'status' => 'in_progress', 'conclusion' => null, 'started_at' => '2026-12-10T12:30:30Z', 'completed_at' => null, 'html_url' => 'https://github.com/Acme/admin/actions/runs/7/job/1', 'steps' => [
            ['name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success', 'number' => 1],
            ['name' => 'Build the work item with Claude', 'status' => 'in_progress', 'conclusion' => null, 'number' => 2],
        ]],
        ['name' => 'publish', 'status' => 'queued', 'conclusion' => null, 'started_at' => null, 'completed_at' => null, 'html_url' => null, 'steps' => []],
    ]])]);

    $this->actingAs(member($issue->project))
        ->getJson("/issues/{$issue->identifier}/agent/progress")
        ->assertOk()
        ->assertJsonPath('run.url', 'https://github.com/Acme/admin/actions/runs/7')
        ->assertJsonPath('jobs', [
            ['name' => 'build', 'status' => 'in_progress', 'conclusion' => null, 'steps' => [
                ['name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success'],
                ['name' => 'Build the work item with Claude', 'status' => 'in_progress', 'conclusion' => null],
            ]],
            ['name' => 'publish', 'status' => 'queued', 'conclusion' => null, 'steps' => []],
        ]);
});

it('says there is no run building the ticket, without asking GitHub', function () {
    [$user, $issue] = buildingTicket();
    finishBuilding($issue);
    Http::fake();

    $this->actingAs($user)
        ->getJson("/issues/{$issue->identifier}/agent/progress")
        ->assertOk()
        ->assertExactJson(['run' => null, 'jobs' => []]);

    Http::assertNothingSent();
});

it('shows the run without steps when GitHub cannot be read', function () {
    [$user, $issue] = buildingTicket();
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    $this->actingAs($user)
        ->getJson("/issues/{$issue->identifier}/agent/progress")
        ->assertOk()
        ->assertJsonPath('run.repository', 'acme/admin')
        ->assertJsonPath('jobs', null);
});

it('shows the progress only to people who can see the ticket', function () {
    [, $issue] = buildingTicket();
    Http::fake();

    $this->actingAs(User::factory()->create())
        ->getJson("/issues/{$issue->identifier}/agent/progress")
        ->assertNotFound();
});
