<?php

declare(strict_types=1);

use App\Actions\StartAgentRunAction;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use App\Services\Readiness\ReadinessChecker;
use App\Support\AgentPlan;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeReadinessChecker;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

/**
 * A project Claude can build in two repositories, Acme/app (the default) and
 * Acme/admin, its owner, and a backlog ticket.
 *
 * @return array{0: User, 1: Project, 2: Issue}
 */
function twoRepoProject(): array
{
    config()->set('services.github.agent_token', 'ghp-test');
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    trustForDocsSync($organization);
    $project = projectInOrganization($organization, $user, [
        'key' => 'TWO',
        'claude_enabled' => true,
        'github_repos' => ['https://github.com/Acme/app', 'https://github.com/Acme/admin'],
        'agent_repo' => 'https://github.com/Acme/app',
    ]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog]);
    $issue->forceFill(['branch_name' => "feature/{$issue->identifier}-two-repos"])->save();

    return [$user, $project, $issue];
}

/**
 * @param  list<string>  $repositories
 * @return array<string, mixed>
 */
function plannedReadiness(array $repositories): array
{
    return [
        'ready' => false, 'can_start' => true, 'score' => 70, 'summary' => 'Checked.', 'missing' => [], 'questions' => [],
        'repositories' => $repositories, 'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ];
}

function fakeTwoRepoActions(): void
{
    Http::fake([
        'api.github.com/repos/Acme/*/actions/workflows/claude-ticket.yml/dispatches' => fn (Request $request) => Http::response([
            'workflow_run_id' => str_contains($request->url(), '/Acme/admin/') ? 22 : 11,
            'html_url' => 'https://github.com/run',
        ]),
        'api.github.com/repos/Acme/*' => Http::response(['default_branch' => 'main']),
    ]);
}

/** @return list<string> */
function dispatchedRepositories(): array
{
    return Http::recorded()
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/dispatches'))
        ->map(fn (array $pair) => explode('/', $pair[0]->url())[5])
        ->values()->all();
}

function mergePullRequest(Issue $issue, string $repository, int $number = 1): TestResponse
{
    $body = (string) json_encode([
        'action' => 'closed',
        'repository' => ['full_name' => $repository],
        'pull_request' => ['number' => $number, 'head' => ['ref' => $issue->branch_name], 'html_url' => "https://github.com/{$repository}/pull/{$number}", 'merged' => true],
    ]);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

it('lists the repositories for the check and keeps the ones it names, in its order', function () {
    [$user, , $issue] = twoRepoProject();
    app()->instance(ReadinessChecker::class, $checker = new FakeReadinessChecker([
        'criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => [], 'suggestions' => [],
        'repositories' => ['acme/APP ', 'Acme/elsewhere', 'Acme/admin', 'Acme/app', 7],
    ]));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($checker->tickets[0])->toContain("## Repositories\n\n- Acme/app\n- Acme/admin")
        ->and($issue->refresh()->readiness['repositories'])->toBe(['Acme/app', 'Acme/admin'])
        ->and($issue->agentRepositoryPlan())->toBe(['Acme/app', 'Acme/admin']);
    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.repositories', ['Acme/app', 'Acme/admin']));
});

it('lists no repositories when there is no choice, and plans the default', function () {
    [$user, $project, $issue] = twoRepoProject();
    $project->forceFill(['github_repos' => ['https://github.com/Acme/app']])->save();
    app()->instance(ReadinessChecker::class, $checker = new FakeReadinessChecker([
        'criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => [], 'suggestions' => [], 'repositories' => [],
    ]));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness");

    expect($checker->tickets[0])->not->toContain('## Repositories')
        ->and($issue->refresh()->agentRepositoryPlan())->toBe(['Acme/app']);
    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.repositories', []));
});

it('starts every startable ticket in the repository its plan begins with', function () {
    [$user, $project, $inDefault] = twoRepoProject();
    $inDefault->forceFill(['readiness' => plannedReadiness([])])->save();
    $adminOnly = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::Backlog, 'readiness' => plannedReadiness(['Acme/admin'])]);
    fakeTwoRepoActions();

    $this->actingAs($user)->post('/projects/TWO/agent-runs')->assertRedirect();

    expect(dispatchedRepositories())->toEqualCanonicalizing(['app', 'admin'])
        ->and($adminOnly->activities()->where('type', 'agent_started')->sole()->data['repository'])->toBe('acme/admin');
});

it('offers the next repository of the plan on the ticket', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('pr_merged', ['url' => 'https://github.com/Acme/app/pull/3']);

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentRepository', 'Acme/admin'));
});

it('goes on in the next repository once the first one is merged, instead of closing the ticket', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 11, 'repository' => 'acme/app', 'moved' => true], $user->id);
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 11, 'conclusion' => 'success']);
    fakeTwoRepoActions();

    mergePullRequest($issue, 'Acme/app')->assertNoContent();

    $started = $issue->activities()->where('type', 'agent_started')->orderByDesc('id')->first();
    expect(dispatchedRepositories())->toBe(['admin'])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($started->user_id)->toBe($user->id)
        ->and($started->data)->toMatchArray(['run_id' => 22, 'repository' => 'acme/admin', 'moved' => true])
        ->and($issue->activities()->where('type', 'pr_merged')->sole()->data['repository'])->toBe('acme/app');
});

it('closes the ticket when the last repository of the plan is merged', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 11, 'repository' => 'acme/app', 'moved' => true], $user->id);
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 11, 'conclusion' => 'success']);
    $issue->recordActivity('pr_merged', ['url' => 'https://github.com/Acme/app/pull/3']);
    Http::fake();

    mergePullRequest($issue, 'Acme/admin');

    expect($issue->refresh()->status)->toBe(IssueStatus::Done);
    Http::assertNothingSent();
});

it('closes the ticket as before when Claude never worked on it or the plan has one repository', function (array $plan, bool $started) {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedReadiness($plan)])->save();

    if ($started) {
        $issue->recordActivity('agent_started', ['url' => 'u'], $user->id);
    }

    Http::fake();

    mergePullRequest($issue, 'Acme/app');

    expect($issue->refresh()->status)->toBe(IssueStatus::Done);
    Http::assertNothingSent();
})->with([
    'never started' => [['Acme/app', 'Acme/admin'], false],
    'one repository' => [['Acme/app'], true],
    'merged outside the plan' => [['Acme/admin', 'Acme/admin'], true],
]);

it('puts the ticket back in the backlog when the next step cannot start', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 11, 'repository' => 'acme/app', 'moved' => true], $user->id);
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 11, 'conclusion' => 'success']);
    Http::fake([
        'api.github.com/repos/Acme/admin/actions/workflows/claude-ticket.yml/dispatches' => Http::response([], 404),
        'api.github.com/repos/Acme/admin' => Http::response(['default_branch' => 'main']),
    ]);

    mergePullRequest($issue, 'Acme/app');

    expect($issue->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($issue->activities()->where('type', 'agent_next_failed')->sole()->data)->toBe(['repository' => 'Acme/admin', 'reason' => 'missing'])
        ->and($issue->nextAgentRepository())->toBe('Acme/admin');
});

it('waits for the ticket\'s other open pull requests in the merged repository before the next step', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 11, 'repository' => 'acme/app', 'moved' => true], $user->id);
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 11, 'conclusion' => 'success']);
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/app', 'number' => 66, 'url' => 'https://github.com/Acme/app/pull/66', 'state' => PullRequestState::Open]);
    fakeTwoRepoActions();

    mergePullRequest($issue, 'Acme/app', 68)->assertNoContent();

    expect(dispatchedRepositories())->toBe([])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InReview);

    mergePullRequest($issue, 'Acme/app', 66)->assertNoContent();

    expect(dispatchedRepositories())->toBe(['admin'])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InProgress);
});

it('leaves the ticket as it is when a run for it already started', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InProgress, 'readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 22, 'repository' => 'acme/admin', 'moved' => true], $user->id);
    Cache::add("agent-run:{$issue->id}:acme/admin", true, StartAgentRunAction::LOCK_SECONDS);
    Http::fake();

    mergePullRequest($issue, 'Acme/app');

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->activities()->where('type', 'agent_next_failed')->exists())->toBeFalse();
    Http::assertNothingSent();
});

/**
 * @param  array<string, list<string>>  $needs
 * @return array<string, mixed>
 */
function plannedWithNeeds(array $needs): array
{
    return [...plannedReadiness(array_keys($needs)), 'repository_needs' => $needs];
}

function openPullRequest(Issue $issue, string $repository, int $number = 1): TestResponse
{
    $body = (string) json_encode([
        'action' => 'opened',
        'repository' => ['full_name' => $repository],
        'pull_request' => ['number' => $number, 'state' => 'open', 'draft' => true, 'merged' => false, 'head' => ['ref' => $issue->branch_name], 'html_url' => "https://github.com/{$repository}/pull/{$number}"],
    ]);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

function finishRun(string $repository, int $runId, string $conclusion = 'success'): TestResponse
{
    $body = (string) json_encode([
        'action' => 'completed',
        'workflow_run' => ['id' => $runId, 'path' => '.github/workflows/claude-ticket.yml', 'conclusion' => $conclusion, 'html_url' => "https://github.com/{$repository}/actions/runs/{$runId}"],
        'repository' => ['full_name' => $repository],
    ]);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'workflow_run',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

/** GitHub for a ticket built in Acme/app and Acme/admin: runs, their handover, and the app branch's change. */
function fakePlanGitHub(?string $diff = "diff --git a/routes/api.php b/routes/api.php\n+Route::get('/export');"): void
{
    Http::fake([
        'api.github.com/repos/Acme/*/actions/workflows/claude-ticket.yml/dispatches' => fn (Request $request) => Http::response([
            'workflow_run_id' => str_contains($request->url(), '/Acme/admin/') ? 22 : 11,
            'html_url' => 'https://github.com/run',
        ]),
        'api.github.com/repos/Acme/*/actions/runs/*/artifacts*' => Http::response(['artifacts' => [[
            'size_in_bytes' => 1000,
            'archive_download_url' => 'https://api.github.com/repos/Acme/app/actions/artifacts/99/zip',
        ]]]),
        'api.github.com/repos/Acme/app/actions/artifacts/99/zip' => Http::response(handoverZip("TWO-1 Export\n\nThe export.")),
        'api.github.com/repos/Acme/app/compare/*' => $diff === null ? Http::response('', 404) : Http::response($diff),
        'api.github.com/repos/Acme/*' => Http::response(['default_branch' => 'main']),
    ]);
}

/** @return list<string> the ticket input of every run started, in order */
function dispatchedTickets(): array
{
    return Http::recorded()
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/dispatches'))
        ->map(fn (array $pair) => (string) $pair[0]->data()['inputs']['ticket'])
        ->values()->all();
}

it('keeps which repositories each one needs, only earlier ones of the plan, paired by position', function () {
    [$user, $project, $issue] = twoRepoProject();
    $project->forceFill(['github_repos' => ['https://github.com/Acme/app', 'https://github.com/Acme/admin', 'https://github.com/Acme/api']])->save();
    app()->instance(ReadinessChecker::class, new FakeReadinessChecker([
        'criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => [], 'suggestions' => [],
        'repositories' => ['Acme/api', 'acme/elsewhere', 'Acme/app', 'Acme/admin'],
        'repository_needs' => [[], ['Acme/api'], ['acme/API ', 'Acme/app', 'Acme/elsewhere', 'Acme/api', 9], ['Acme/admin', 'Acme/app']],
    ]));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($issue->refresh()->readiness['repository_needs'])->toBe([
        'Acme/api' => [],
        'Acme/app' => ['Acme/api'],
        'Acme/admin' => ['Acme/app'],
    ])->and(AgentPlan::needs($issue))->toBe([
        'Acme/api' => [],
        'Acme/app' => ['Acme/api'],
        'Acme/admin' => ['Acme/app'],
    ]);
});

it('builds the repositories one after the other for a check that did not say what each needs', function () {
    [, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedReadiness(['Acme/app', 'Acme/admin'])])->save();

    expect(AgentPlan::needs($issue))->toBe(['Acme/app' => [], 'Acme/admin' => ['Acme/app']])
        ->and(AgentPlan::startable($issue))->toBe(['Acme/app']);
});

it('never lets a repository wait on a later one, so two can not wait on each other', function () {
    [, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => ['Acme/admin'], 'Acme/admin' => ['Acme/app']])])->save();

    expect(AgentPlan::needs($issue))->toBe(['Acme/app' => [], 'Acme/admin' => ['Acme/app']]);
});

it('starts every repository that needs no other side by side', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    fakePlanGitHub();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['context' => 'Use the blue button.'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(dispatchedRepositories())->toBe(['app', 'admin'])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->activities()->where('type', 'agent_started')->pluck('data')->pluck('repository')->all())->toBe(['acme/app', 'acme/admin'])
        ->and($issue->comments()->count())->toBe(1)
        ->and(dispatchedTickets()[0])->toContain('Use the blue button.')
        ->and(dispatchedTickets()[1])->toContain('Use the blue button.');
});

it('starts only the repository a person picks, outside the plan', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    fakePlanGitHub();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['repository' => 'Acme/admin'])->assertRedirect();

    expect(dispatchedRepositories())->toBe(['admin']);
});

it('starts a repository that needs another once that one is built, with its change, and goes to review when both are', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => ['Acme/app']])])->save();
    fakePlanGitHub();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    expect(dispatchedRepositories())->toBe(['app']);

    // The app's pull request opens while its run still ends: the admin is not built yet.
    openPullRequest($issue, 'Acme/app', 5)->assertNoContent();

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress);

    finishRun('Acme/app', 11)->assertNoContent();

    $admin = dispatchedTickets()[1];
    expect(dispatchedRepositories())->toBe(['app', 'admin'])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($admin)->toContain('## Built first in other repositories')
        ->and($admin)->toContain("### Acme/app\n\nBranch {$issue->branch_name}, pull request https://github.com/Acme/app/pull/5, not merged yet.")
        ->and($admin)->toContain("```diff\ndiff --git a/routes/api.php b/routes/api.php\n+Route::get('/export');\n```")
        ->and(dispatchedTickets()[0])->not->toContain('Built first');

    openPullRequest($issue, 'Acme/admin', 8)->assertNoContent();

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview);
});

it('moves the ticket to review when the last run ends, when both pull requests opened while the other still built', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    fakePlanGitHub();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    openPullRequest($issue, 'Acme/app', 5);
    openPullRequest($issue, 'Acme/admin', 8);

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress);

    finishRun('Acme/app', 11);

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress);

    finishRun('Acme/admin', 22);

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview)
        ->and(dispatchedRepositories())->toBe(['app', 'admin']);
});

it('keeps the ticket in progress, not the backlog, when one repository fails while another is built', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    fakePlanGitHub();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();
    openPullRequest($issue, 'Acme/app', 5);
    finishRun('Acme/app', 11);

    finishRun('Acme/admin', 22, 'failure');

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->comments()->where('author_name', 'Claude')->count())->toBe(1);
});

it('waits with closing the ticket while another repository is still being built', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['status' => IssueStatus::InReview, 'readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 22, 'repository' => 'acme/admin', 'moved' => true], $user->id);
    Http::fake();

    mergePullRequest($issue, 'Acme/app');

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview);
    Http::assertNothingSent();
});

it('shows where each repository of the plan is on the ticket', function () {
    [$user, , $issue] = twoRepoProject();
    $project = $issue->project;
    $project->forceFill(['github_repos' => ['https://github.com/Acme/app', 'https://github.com/Acme/admin', 'https://github.com/Acme/api', 'https://github.com/Acme/web']])->save();
    $issue->forceFill(['readiness' => plannedWithNeeds([
        'Acme/api' => [], 'Acme/app' => ['Acme/api'], 'Acme/admin' => [], 'Acme/web' => ['Acme/app'],
    ])])->save();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 1, 'repository' => 'acme/api'], $user->id);
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 1, 'conclusion' => 'success']);
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/api', 'number' => 1, 'url' => 'https://github.com/Acme/api/pull/1', 'state' => PullRequestState::Open]);
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 2, 'repository' => 'acme/app'], $user->id);

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.repositorySteps', [
            ['repository' => 'Acme/api', 'state' => 'built', 'needs' => []],
            ['repository' => 'Acme/app', 'state' => 'building', 'needs' => ['Acme/api']],
            ['repository' => 'Acme/admin', 'state' => 'now', 'needs' => []],
            ['repository' => 'Acme/web', 'state' => 'waiting', 'needs' => ['Acme/app']],
        ]));

    PullRequest::query()->where('repository', 'acme/api')->update(['state' => PullRequestState::Merged]);

    expect(AgentPlan::steps($issue)[0]['state'])->toBe('merged');
});

it('still starts a waiting repository, without the change, when GitHub cannot give it', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => ['Acme/app']])])->save();
    fakePlanGitHub(null);
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();
    openPullRequest($issue, 'Acme/app', 5);

    finishRun('Acme/app', 11);

    expect(dispatchedRepositories())->toBe(['app', 'admin'])
        ->and(dispatchedTickets()[1])->toContain("Branch {$issue->branch_name}, pull request https://github.com/Acme/app/pull/5, not merged yet.")
        ->and(dispatchedTickets()[1])->not->toContain('```diff');
});

it('cuts a long change off at the limit for what the run builds on', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => ['Acme/app']])])->save();
    fakePlanGitHub(str_repeat('x', 30000));
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();
    openPullRequest($issue, 'Acme/app', 5);

    finishRun('Acme/app', 11);

    expect(dispatchedTickets()[1])->toContain(str_repeat('x', 20000)."\n```")
        ->and(dispatchedTickets()[1])->not->toContain(str_repeat('x', 20001));
});

it('starts a repository again from the button after its run ended without a pull request, but never on its own', function () {
    [$user, , $issue] = twoRepoProject();
    $issue->forceFill(['readiness' => plannedWithNeeds(['Acme/app' => [], 'Acme/admin' => []])])->save();
    fakePlanGitHub();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();
    finishRun('Acme/admin', 22, 'failure');
    openPullRequest($issue, 'Acme/app', 5);

    finishRun('Acme/app', 11);

    expect(dispatchedRepositories())->toBe(['app', 'admin'])
        ->and(AgentPlan::steps($issue)[1]['state'])->toBe('now');

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect();

    expect(dispatchedRepositories())->toBe(['app', 'admin', 'admin']);
});
