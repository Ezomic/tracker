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
    Cache::add("agent-run:{$issue->id}", true, StartAgentRunAction::LOCK_SECONDS);
    Http::fake();

    mergePullRequest($issue, 'Acme/app');

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->activities()->where('type', 'agent_next_failed')->exists())->toBeFalse();
    Http::assertNothingSent();
});
