<?php

declare(strict_types=1);

use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Enums\ProjectLevel;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

it('starts the workflow on the default branch with the ticket, and moves the ticket to in progress', function () {
    [$user, , $issue] = agentProject();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request->hasHeader('Authorization', 'Bearer ghp-test')
        && $request['ref'] === 'main'
        && $request['return_run_details'] === true
        && $request['inputs']['identifier'] === $issue->identifier
        && $request['inputs']['branch'] === $issue->branch_name
        && str_contains($request['inputs']['ticket'], 'Export to PDF'));
    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->activities()->where('type', 'agent_started')->sole()->data)->toBe([
            'url' => 'https://github.com/Ezomic/tracker/actions/runs/7',
            'run_id' => 7,
            'repository' => 'ezomic/tracker',
            'moved' => true,
            'branch' => $issue->branch_name,
        ]);
});

it('hands the agent the open questions with their suggested answers as assumptions', function () {
    [$user, , $issue] = agentProject();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'can_start' => true, 'score' => 86, 'summary' => 'Almost.', 'missing' => [],
        'questions' => ['Who may export?', 'Which paper size?'], 'suggestions' => ['Admins only.', ''],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && str_ends_with($request['inputs']['ticket'], "## Assumed answers to open questions\n\n- **Who may export?** Admins only.\n- **Which paper size?** (no assumption: ask this in the pull request)"));
});

it('hands the agent the extra context last, and keeps it on the ticket as a comment', function () {
    [$user, , $issue] = agentProject();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'can_start' => true, 'score' => 86, 'summary' => 'Almost.', 'missing' => [],
        'questions' => ['Who may export?'], 'suggestions' => ['Admins only.'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => "Use fake data.\nNo export yet."])
        ->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && str_ends_with($request['inputs']['ticket'], "- **Who may export?** Admins only.\n\n## Extra context from {$user->name} for this run\n\nWhere it disagrees with the ticket or the assumed answers above, follow this.\n\nUse fake data.\nNo export yet."));
    expect($issue->comments()->sole())
        ->user_id->toBe($user->id)
        ->body->toBe("**Context given to Claude's run:**\n\nUse fake data.\nNo export yet.")
        ->and($issue->refresh()->readiness['fingerprint'])->toBe($issue->readinessFingerprint())
        ->and($issue->readiness['questions'])->toBe(['Who may export?']);
});

it('writes the context comment in the language of the person starting the run', function () {
    [$user, , $issue] = agentProject();
    $user->forceFill(['locale' => 'nl'])->save();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => 'Gebruik nepdata.'])->assertRedirect()->assertSessionHasNoErrors();

    expect($issue->comments()->sole()->body)->toBe("**Context meegegeven aan de run van Claude:**\n\nGebruik nepdata.")
        ->and($issue->refresh()->readiness)->toBeNull();
});

it('leaves the ticket text and the comments alone without extra context', function (?string $context) {
    [$user, , $issue] = agentProject();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => $context])->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && ! str_contains($request['inputs']['ticket'], 'Extra context'));
    expect($issue->comments()->count())->toBe(0);
})->with(['missing' => null, 'only spaces' => "  \n "]);

it('keeps no comment when the run does not start', function () {
    [$user, , $issue] = agentProject();
    fakeGitHubActions(dispatchStatus: 404);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => 'Use fake data.'])
        ->assertRedirect()->assertSessionHasErrors('agent');

    expect($issue->comments()->count())->toBe(0);
});

it('keeps the extra context whole when the ticket is too long for the run', function () {
    [$user, , $issue] = agentProject();
    $issue->forceFill(['description' => str_repeat('a', 60000)])->saveQuietly();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => 'Gebruik nepdata: één lijst, geen “echte” namen.'])->assertRedirect();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && mb_strlen($request['inputs']['ticket']) === 50000
        && str_ends_with($request['inputs']['ticket'], 'Gebruik nepdata: één lijst, geen “echte” namen.'));
});

it('refuses extra context that is not text or too long', function (mixed $context) {
    [$user, , $issue] = agentProject();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => $context])->assertSessionHasErrors('context');

    Http::assertNothingSent();
    expect($issue->refresh()->status)->toBe(IssueStatus::Backlog);
})->with(['too long' => str_repeat('a', 5001), 'a list' => [['a']]]);

it('starts in another linked repository when one is picked, and refuses one that is not linked', function () {
    [$user, $project, $issue] = agentProject();
    $project->forceFill(['github_repos' => ['https://github.com/Ezomic/tracker', 'Ezomic/infra']])->save();
    Http::fake([
        'api.github.com/repos/Ezomic/infra/actions/workflows/claude-ticket.yml/dispatches' => Http::response(['workflow_run_id' => 8, 'html_url' => 'https://github.com/Ezomic/infra/actions/runs/8']),
        'api.github.com/repos/Ezomic/infra' => Http::response(['default_branch' => 'main']),
    ]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['repository' => 'Ezomic/infra'])->assertRedirect()->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.github.com/repos/Ezomic/infra/actions/workflows/claude-ticket.yml/dispatches');

    Cache::flush();
    // That run has ended; a run still building the ticket refuses a new start.
    $issue->recordActivity('agent_finished', ['url' => 'https://github.com/Ezomic/infra/actions/runs/8', 'run_id' => 8, 'conclusion' => 'success']);
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['repository' => 'someone/else'])
        ->assertSessionHasErrors(['agent' => __('Claude can only be started in a repository linked to this project.')]);
    Http::assertSentCount(2);
});

it('offers every linked repository on the ticket, the chosen one first', function () {
    [$user, $project, $issue] = agentProject();
    $project->forceFill(['github_repos' => ['Ezomic/infra', 'https://github.com/Ezomic/tracker']])->save();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentRepository', 'Ezomic/tracker')
        ->where('agentRepositories', ['Ezomic/tracker', 'Ezomic/infra']));
});

it('names the run after the Azure work item for a ticket synced from Azure', function () {
    [$user, , $issue] = agentProject();
    $issue->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '15', 'branch_name' => "feature/{$issue->identifier}-export-to-pdf"])->saveQuietly();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request['inputs']['identifier'] === 'AB#15'
        && $request['inputs']['branch'] === 'feature/AB15-'.str_replace('-', '', $issue->identifier).'-export-to-pdf');
});

it('keeps the tracker names for tickets from elsewhere', function (array $attributes) {
    [$user, , $issue] = agentProject();
    $issue->forceFill($attributes)->saveQuietly();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request['inputs']['identifier'] === $issue->identifier
        && $request['inputs']['branch'] === $issue->branch_name);
})->with([
    'made in the tracker' => [['source' => null, 'external_ref' => null]],
    'another source' => [['source' => 'sentry', 'external_ref' => '15']],
    'an Azure ref that is not a number' => [['source' => AzureSync::SOURCE, 'external_ref' => 'abc']],
]);

it('links to the workflow runs when GitHub gives no run', function () {
    [$user, , $issue] = agentProject();
    fakeGitHubActions(204, []);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertSessionHasNoErrors();

    expect($issue->activities()->where('type', 'agent_started')->sole()->data)
        ->toBe(['url' => 'https://github.com/Ezomic/tracker/actions/workflows/claude-ticket.yml']);
});

it('leaves a ticket that is already further along where it is', function () {
    [$user, , $issue] = agentProject();
    $issue->forceFill(['status' => IssueStatus::InReview])->save();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent");

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview)
        ->and($issue->activities()->where('type', 'agent_started')->sole()->data['moved'])->toBeFalse();
});

it('starts one run for a double click', function () {
    [$user, , $issue] = agentProject();
    fakeGitHubActions();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertSessionHasNoErrors();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertSessionHasErrors('agent');

    Http::assertSentCount(2);
});

it('explains a missing workflow and lets you try again after fixing it', function () {
    [$user, , $issue] = agentProject();
    Http::fake([
        'api.github.com/repos/Ezomic/tracker/actions/workflows/claude-ticket.yml/dispatches' => Http::sequence()
            ->push(['message' => 'Not Found'], 404)
            ->push(['html_url' => 'https://github.com/Ezomic/tracker/actions/runs/8']),
        'api.github.com/repos/Ezomic/tracker' => Http::response(['default_branch' => 'main']),
    ]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertSessionHasErrors(['agent' => __('The repository :repository has no :workflow workflow, or the token cannot see it.', ['repository' => 'Ezomic/tracker', 'workflow' => '.github/workflows/claude-ticket.yml'])]);

    expect($issue->refresh()->status)->toBe(IssueStatus::Backlog);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertSessionHasNoErrors();
});

it('refuses members who cannot manage the project', function () {
    [, $project, $issue] = agentProject();
    Http::fake();

    $this->actingAs(member($project, ProjectLevel::Write))->post("/issues/{$issue->identifier}/agent")->assertForbidden();

    Http::assertNothingSent();
});

it('refuses without a token, without a chosen repository, or outside the trusted organization', function (Closure $break) {
    [$user, $project, $issue] = agentProject();
    $break($project);
    Http::fake();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertForbidden();

    Http::assertNothingSent();
})->with([
    'no token' => fn () => config()->set('services.github.agent_token', ''),
    'no repository' => fn (Project $project) => $project->forceFill(['agent_repo' => null])->save(),
    'repository no longer linked' => fn (Project $project) => $project->forceFill(['github_repos' => ['https://github.com/Ezomic/other']])->save(),
    'untrusted organization' => fn () => config()->set('services.github.docs_organization_id', null),
]);

it('shows the button only to project admins when it can run', function () {
    [$user, $project, $issue] = agentProject();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentRepository', 'Ezomic/tracker'));

    $this->actingAs(member($project, ProjectLevel::Write))->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentRepository', null));
});

it('saves the repository Claude works in, only from the linked ones', function () {
    [$user, $project] = agentProject();
    $repos = ['https://github.com/Ezomic/tracker', 'Ezomic/infra'];

    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => 'Agent', 'github_repos' => $repos, 'agent_repo' => 'Ezomic/infra'])
        ->assertSessionHasNoErrors();
    expect($project->refresh()->agent_repo)->toBe('Ezomic/infra');

    $this->actingAs($user)->patch("/projects/{$project->id}", ['name' => 'Agent', 'github_repos' => $repos, 'agent_repo' => 'someone/else'])
        ->assertSessionHasErrors('agent_repo');
    expect($project->refresh()->agent_repo)->toBe('Ezomic/infra');
});

/**
 * @param  array<string, mixed>  $readiness
 * @return array<string, mixed>
 */
function readinessWith(array $readiness): array
{
    return [
        'ready' => false, 'score' => 80, 'summary' => 'Checked.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
        ...$readiness,
    ];
}

it('starts Claude on every startable backlog ticket of the project, and nothing else', function () {
    [$user, $project, $notChecked] = agentProject();
    $make = fn (array $attributes) => Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, ...$attributes]);
    $canStart = $make(['readiness' => readinessWith(['can_start' => true])]);
    $ready = $make(['readiness' => readinessWith(['ready' => true])]);
    $needsInfo = $make(['readiness' => readinessWith(['can_start' => false])]);
    $started = $make(['status' => IssueStatus::InProgress, 'readiness' => readinessWith(['can_start' => true])]);
    $archived = $make(['archived_at' => now(), 'readiness' => readinessWith(['can_start' => true])]);
    $epic = $make(['readiness' => readinessWith(['can_start' => true])]);
    $make(['parent_id' => $epic->id, 'status' => IssueStatus::Done]);
    fakeGitHubActions();

    $this->actingAs($user)->get('/AGT/board')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agent', ['repository' => 'Ezomic/tracker', 'startable' => 2, 'autoStart' => ['enabled' => false, 'maxRunning' => 2], 'autoMerge' => false]));

    $this->actingAs($user)->post('/projects/AGT/agent-runs')->assertRedirect()
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Claude is starting on 2 tickets.']);

    $dispatched = Http::recorded()
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/dispatches'))
        ->map(fn (array $pair) => $pair[0]['inputs']['identifier'])
        ->sort()->values()->all();
    expect($dispatched)->toBe(collect([$canStart->identifier, $ready->identifier])->sort()->values()->all())
        ->and($canStart->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($ready->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($notChecked->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($needsInfo->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($archived->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($epic->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($started->refresh()->activities()->where('type', 'agent_started')->exists())->toBeFalse();
});

it('leaves tickets that wait on an unfinished ticket out of start all, and names the blockers on the board', function () {
    [$user, $project] = agentProject();
    $make = fn (array $attributes = []) => Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, 'readiness' => readinessWith(['can_start' => true]), ...$attributes]);
    $openBlocker = $make(['status' => IssueStatus::InReview, 'board_position' => 1]);
    $doneBlocker = $make(['status' => IssueStatus::Done, 'board_position' => 2]);
    $waiting = $make(['board_position' => 3]);
    $free = $make(['board_position' => 4]);
    $related = $make(['board_position' => 5]);
    $waiting->links()->create(['related_issue_id' => $openBlocker->id, 'relation' => IssueRelation::BlockedBy]);
    $waiting->links()->create(['related_issue_id' => $doneBlocker->id, 'relation' => IssueRelation::BlockedBy]);
    $free->links()->create(['related_issue_id' => $doneBlocker->id, 'relation' => IssueRelation::BlockedBy]);
    $related->links()->create(['related_issue_id' => $openBlocker->id, 'relation' => IssueRelation::RelatesTo]);
    $openBlocker->links()->create(['related_issue_id' => $waiting->id, 'relation' => IssueRelation::Blocks]);
    fakeGitHubActions();

    $this->actingAs($user)->get('/AGT/board')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agent.startable', 2)
        ->where('issues', fn ($issues) => collect($issues)->pluck('blockedBy', 'identifier')->filter()->all() === [
            $waiting->identifier => [$openBlocker->identifier],
        ]));

    $this->actingAs($user)->post('/projects/AGT/agent-runs')->assertRedirect();

    expect($free->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($related->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($waiting->refresh()->status)->toBe(IssueStatus::Backlog);
});

it('keeps starting the rest when one ticket cannot start, and names it', function () {
    [$user, $project] = agentProject();
    $busy = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, 'readiness' => readinessWith(['can_start' => true]), 'board_position' => 1]);
    $free = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, 'readiness' => readinessWith(['can_start' => true]), 'board_position' => 2]);
    Cache::add("agent-run:{$busy->id}:ezomic/tracker", true, 600);
    fakeGitHubActions();

    $this->actingAs($user)->post('/projects/AGT/agent-runs')
        ->assertInertiaFlash('toast', ['type' => 'error', 'message' => "Claude is starting on 1 ticket. Not started: {$busy->identifier}."]);

    expect($free->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($busy->refresh()->status)->toBe(IssueStatus::Backlog);
});

it('offers starting every startable ticket only to project admins when Claude can run', function () {
    [$user, $project] = agentProject();
    Http::fake();

    $this->actingAs(member($project, ProjectLevel::Write))->get('/AGT/board')->assertInertia(fn (AssertableInertia $page) => $page->where('agent', null));
    $this->actingAs(member($project, ProjectLevel::Write))->post('/projects/AGT/agent-runs')->assertForbidden();
    $this->actingAs($user)->get('/issues/board')->assertInertia(fn (AssertableInertia $page) => $page->where('agent', null));

    $project->forceFill(['agent_repo' => null])->save();
    $this->actingAs($user)->get('/AGT/board')->assertInertia(fn (AssertableInertia $page) => $page->where('agent', null));
    $this->actingAs($user)->post('/projects/AGT/agent-runs')->assertForbidden();

    Http::assertNothingSent();
});

it('never starts Claude on an epic, and offers no build there', function () {
    [$user, $project, $epic] = agentProject();
    Issue::factory()->create(['project_id' => $project->id, 'parent_id' => $epic->id]);
    Http::fake();

    $this->actingAs($user)->post("/issues/{$epic->identifier}/agent")
        ->assertSessionHasErrors(['agent' => 'Claude does not build an epic: start it on its sub-issues.']);

    Http::assertNothingSent();
    expect($epic->refresh()->status)->toBe(IssueStatus::Backlog);
    $this->actingAs($user)->get("/issues/{$epic->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentRepository', null));
});
