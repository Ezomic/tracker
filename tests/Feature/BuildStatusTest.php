<?php

declare(strict_types=1);

use App\Actions\BuildStatusSnapshotAction;
use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Enums\PullRequestState;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * A GitHub workflow run as the runs list gives it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ghRun(int $id, array $overrides = []): array
{
    return [
        'id' => $id,
        'name' => 'ci',
        'path' => '.github/workflows/ci.yml',
        'event' => 'workflow_dispatch',
        'status' => 'queued',
        'conclusion' => null,
        'head_branch' => 'main',
        'head_sha' => "sha{$id}",
        'pull_requests' => [],
        'html_url' => "https://github.com/acme/app/actions/runs/{$id}",
        'created_at' => '2026-12-17T10:00:00Z',
        'run_started_at' => '2026-12-17T10:00:00Z',
        'updated_at' => '2026-12-17T10:00:00Z',
        ...$overrides,
    ];
}

/**
 * Answer the build status's GitHub reads for acme/app: the organization's
 * runners, the newest runs (running, queued and recent together), and jobs.
 * A list left null answers 403; anything else asked for answers 404.
 *
 * @param  array{orgRunners?: list<array<string, mixed>>|null, recent?: list<array<string, mixed>>, queued?: list<array<string, mixed>>, running?: list<array<string, mixed>>|null, jobs?: array<int, list<array<string, mixed>>>}  $answers
 */
function fakeGitHub(array $answers): void
{
    $answers += ['orgRunners' => [], 'recent' => [], 'queued' => [], 'running' => [], 'jobs' => []];
    $list = fn (?array $rows, string $key) => $rows === null
        ? Http::response(['message' => 'Resource not accessible by personal access token'], 403)
        : Http::response([$key => $rows, 'total_count' => count($rows)], 200, ['ETag' => '"'.md5(json_encode($rows)).'"']);

    Http::fake(function (Request $request) use ($answers, $list) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/orgs/acme/actions/runners' => $list($answers['orgRunners'], 'runners'),
            preg_match('#^/repos/acme/app/actions/runs/(\d+)/jobs$#', $path, $m) === 1 => $list($answers['jobs'][(int) $m[1]] ?? [], 'jobs'),
            // One list of the newest runs holds them all.
            $path === '/repos/acme/app/actions/runs' => $list($answers['running'] === null ? null : [...$answers['running'], ...$answers['queued'], ...$answers['recent']], 'workflow_runs'),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    });
}

/**
 * The trusted organization with a project linked to acme/app, and a member.
 *
 * @return array{0: Organization, 1: User, 2: Project}
 */
function buildStatusSetup(OrganizationRole $role = OrganizationRole::Member): array
{
    [$organization, $user] = organizationWith($role);
    trustForDocsSync($organization);
    config()->set('services.github.agent_token', 'test-token');
    config()->set('services.github.build_status_repositories', '');
    $project = projectInOrganization($organization, $user, ['key' => 'PB', 'github_repos' => ['https://github.com/acme/app']]);

    return [$organization, $user, $project];
}

function buildTicket(Project $project, string $title = 'Export'): Issue
{
    return (new CreateIssueAction)->handle($project, $title, IssueType::Feature);
}

it('shows each runner with the job, run and ticket it is busy with', function () {
    [, $user, $project] = buildStatusSetup();
    $issue = buildTicket($project);
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/acme/app/actions/runs/20', 'run_id' => 20, 'repository' => 'acme/app']);

    fakeGitHub([
        'orgRunners' => [
            ['id' => 1, 'name' => 'ci-org-2', 'status' => 'online', 'busy' => false, 'labels' => [['name' => 'self-hosted']]],
            ['id' => 2, 'name' => 'agent-app-1', 'status' => 'online', 'busy' => true, 'labels' => [['name' => 'personable-agent']]],
        ],
        'running' => [ghRun(20, ['name' => 'claude-ticket', 'path' => '.github/workflows/claude-ticket.yml', 'status' => 'in_progress', 'updated_at' => '2026-12-17T10:05:00Z'])],
        'jobs' => [20 => [
            ['id' => 200, 'run_id' => 20, 'name' => 'build', 'status' => 'in_progress', 'runner_name' => 'agent-app-1', 'html_url' => 'https://github.com/acme/app/actions/runs/20/job/200', 'started_at' => '2026-12-17T10:01:00Z'],
        ]],
    ]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('build/Status')
            ->where('status.available', true)
            ->where('status.repositories', ['acme/app'])
            ->where('status.problems', [])
            ->where('status.runners.0.name', 'agent-app-1')
            ->where('status.runners.0.scope', 'organization')
            ->where('status.runners.0.job.name', 'build')
            ->where('status.runners.0.job.workflow', 'claude-ticket')
            ->where('status.runners.0.job.runId', 20)
            ->where('status.runners.0.job.ticket', ['key' => $issue->identifier, 'title' => 'Export', 'url' => "/issues/{$issue->identifier}"])
            ->where('status.runners.1.name', 'ci-org-2')
            ->where('status.runners.1.scope', 'organization')
            ->where('status.runners.1.job', null)
            ->where('status.runs.0.id', 20)
            ->where('status.runs.0.ticket.key', $issue->identifier));
});

it('lists the runs that have not ended, running first, with the ticket from the branch', function () {
    [, $user, $project] = buildStatusSetup();
    $issue = buildTicket($project);
    $branch = "feature/AB41-{$issue->project->key}{$issue->number}-export";

    fakeGitHub([
        'recent' => [
            ghRun(31, ['status' => 'pending', 'head_branch' => $branch, 'created_at' => '2026-12-17T09:00:00Z']),
            ghRun(30, ['status' => 'completed', 'conclusion' => 'success']),
        ],
        'queued' => [ghRun(32, ['head_branch' => 'main', 'created_at' => '2026-12-17T09:30:00Z'])],
        'running' => [ghRun(33, ['status' => 'in_progress', 'event' => 'pull_request', 'pull_requests' => [['number' => 9]], 'head_branch' => $branch, 'created_at' => '2026-12-17T09:45:00Z'])],
    ]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.runs', fn ($runs) => collect($runs)->pluck('id')->all() === [33, 31, 32])
            ->where('status.runs.0.pullRequests', [9])
            ->where('status.runs.0.ticket.key', $issue->identifier)
            ->where('status.runs.1.status', 'pending')
            ->where('status.runs.1.ticket.key', $issue->identifier)
            ->where('status.runs.2.ticket', null));
});

it('finds the ticket synced from the Azure work item a branch names', function () {
    [, $user, $project] = buildStatusSetup();
    $issue = buildTicket($project);
    $issue->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '41'])->save();

    fakeGitHub(['queued' => [ghRun(40, ['head_branch' => 'feature/AB41-something'])]]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page->where('status.runs.0.ticket.key', $issue->identifier));
});

it('names the permission the token lacks and still shows the rest', function () {
    [, $user] = buildStatusSetup();

    fakeGitHub([
        'orgRunners' => null,
        'queued' => [ghRun(60)],
    ]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.problems', [[
                'source' => 'acme (organization runners)',
                'problem' => 'forbidden',
                'status' => 403,
                'permission' => BuildStatusSnapshotAction::ORG_RUNNERS_PERMISSION,
            ]])
            ->where('status.runners', [])
            ->where('status.runs.0.id', 60));
});

it('names no problem for an owner without organization runners', function () {
    [, $user] = buildStatusSetup();
    // A personal account is no organization: GitHub answers 404 for its runners.
    config()->set('services.github.build_status_repositories', 'someone/tool');
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match ($path) {
            '/orgs/acme/actions/runners' => Http::response(['runners' => [['id' => 1, 'name' => 'ci-org-1', 'status' => 'online', 'busy' => false, 'labels' => []]], 'total_count' => 1], 200),
            '/orgs/someone/actions/runners' => Http::response(['message' => 'Not Found'], 404),
            default => Http::response(['workflow_runs' => [], 'total_count' => 0], 200),
        };
    });

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.repositories', ['acme/app', 'someone/tool'])
            ->where('status.problems', [])
            ->where('status.runners', fn ($runners) => collect($runners)->pluck('name')->all() === ['ci-org-1']));
});

it('reads no repository runners, only the organization\'s', function () {
    [, $user] = buildStatusSetup();
    config()->set('services.github.build_status_repositories', 'acme/tool');
    fakeGitHub(['orgRunners' => [['id' => 1, 'name' => 'ci-org-1', 'status' => 'online', 'busy' => false, 'labels' => []]]]);

    $this->actingAs($user)->get('/build-status')->assertOk();

    $runnerReads = collect(Http::recorded())->map(fn (array $pair) => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
        ->filter(fn (string $path) => str_ends_with($path, '/actions/runners'))
        ->values()
        ->all();

    expect($runnerReads)->toBe(['/orgs/acme/actions/runners']);
});

it('names one problem per repository whose runs it cannot read', function () {
    [, $user] = buildStatusSetup();

    Http::fake(['*' => Http::response(['message' => 'Resource not accessible'], 403)]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.problems', fn ($problems) => collect($problems)->pluck('source')->all() === [
                'acme (organization runners)',
                'acme/app (workflow runs)',
            ])
            ->where('status.problems.1.permission', BuildStatusSnapshotAction::RUNS_PERMISSION)
            ->where('status.runs', []));
});

it('leaves out a repository the token cannot see at all, without asking more of GitHub for it', function () {
    [, $user] = buildStatusSetup();
    // GitHub answers 404 for a repository missing from a fine-grained token's list.
    config()->set('services.github.build_status_repositories', 'acme/hidden');
    fakeGitHub(['queued' => [ghRun(65)]]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.problems', [])
            ->where('status.repositories', ['acme/app'])
            ->where('status.runs.0.id', 65));

    $hidden = collect(Http::recorded())->map(fn (array $pair) => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
        ->filter(fn (string $path) => str_starts_with($path, '/repos/acme/hidden/'))
        ->values()
        ->all();

    expect($hidden)->toBe(['/repos/acme/hidden/actions/runs']);
});

it('still names the problem of a repository it may see but not read', function () {
    [, $user] = buildStatusSetup();
    config()->set('services.github.build_status_repositories', 'acme/hidden,acme/locked');
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_starts_with($path, '/repos/acme/locked/') => Http::response(['message' => 'Resource not accessible by personal access token'], 403),
            str_starts_with($path, '/repos/acme/hidden/') => Http::response(['message' => 'Not Found'], 404),
            default => Http::response(['runners' => [], 'workflow_runs' => [], 'total_count' => 0], 200),
        };
    });

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.repositories', ['acme/app', 'acme/locked'])
            ->where('status.problems', fn ($problems) => collect($problems)->pluck('source')->all() === [
                'acme/locked (workflow runs)',
            ])
            ->where('status.problems.0.permission', BuildStatusSnapshotAction::RUNS_PERMISSION));
});

it('does not ask for a permission when GitHub itself failed', function () {
    [, $user] = buildStatusSetup();

    Http::fake(['*' => Http::response('', 502)]);

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.problems.0.problem', 'error')
            ->where('status.problems.0.status', 502)
            ->where('status.problems.0.permission', ''));
});

it('reads GitHub once for many viewers while the copy is fresh', function () {
    [, $user] = buildStatusSetup();
    fakeGitHub(['queued' => [ghRun(70)]]);

    $this->actingAs($user)->get('/build-status')->assertOk();
    $calls = count(Http::recorded());
    $this->actingAs($user)->get('/build-status')->assertOk();
    $this->actingAs($user)->getJson('/build-status/badges')->assertOk();

    expect($calls)->toBe(2) // org runners, the newest runs
        ->and(Http::recorded())->toHaveCount($calls);
});

it('asks again with the ETag and reuses the kept answer on a 304', function () {
    [, $user] = buildStatusSetup();
    fakeGitHub(['queued' => [ghRun(80)]]);
    $this->actingAs($user)->get('/build-status')->assertOk();
    Cache::forget(BuildStatusSnapshotAction::CACHE_KEY);

    Http::fake(fn (Request $request) => $request->hasHeader('If-None-Match')
        ? Http::response('', 304)
        : Http::response(['message' => 'unconditional'], 500));

    $this->actingAs($user)
        ->get('/build-status')
        ->assertInertia(fn ($page) => $page
            ->where('status.problems', [])
            ->where('status.runs.0.id', 80));
});

it('reads the jobs of a running run again only once the run changed', function () {
    [, $user] = buildStatusSetup();
    $running = ghRun(90, ['status' => 'in_progress', 'updated_at' => '2026-12-17T10:00:00Z']);
    fakeGitHub(['running' => [$running], 'jobs' => [90 => [['id' => 1, 'run_id' => 90, 'name' => 'verify', 'status' => 'in_progress', 'runner_name' => 'ci-org-1']]]]);
    $this->actingAs($user)->get('/build-status');
    Cache::forget(BuildStatusSnapshotAction::CACHE_KEY);

    $this->actingAs($user)->get('/build-status')->assertInertia(fn ($page) => $page->where('status.runs.0.jobs.0.name', 'verify'));

    expect(collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), '/jobs'))->count())->toBe(1);
});

it('watches the extra repositories the setting names, and none without a token', function () {
    [, $user] = buildStatusSetup();
    config()->set('services.github.build_status_repositories', ' Acme/Infra, not a repo,acme/app ');

    expect(app(BuildStatusSnapshotAction::class)->repositories())->toBe(['acme/app', 'acme/infra']);

    config()->set('services.github.agent_token', '');
    Http::fake();

    $this->actingAs($user)->get('/build-status')->assertInertia(fn ($page) => $page->where('status.available', false));
    Http::assertNothingSent();
});

it('is only for the trusted organization\'s members', function (OrganizationRole $role, int $status) {
    [, $user] = buildStatusSetup($role);
    fakeGitHub([]);

    $this->actingAs($user)->get('/build-status')->assertStatus($status);
    $this->actingAs($user)->getJson('/build-status/badges')->assertStatus($status);
})->with([
    'owner' => [OrganizationRole::Owner, 200],
    'member' => [OrganizationRole::Member, 200],
    'guest' => [OrganizationRole::Guest, 403],
]);

it('is closed to members of another organization', function () {
    buildStatusSetup();
    [, $stranger] = organizationWith(OrganizationRole::Owner);

    $this->actingAs($stranger)->get('/build-status')->assertForbidden();
});

it('tells the board whether to link the build status and ask for badges', function () {
    [, $user, $project] = buildStatusSetup();
    [, $stranger] = organizationWith(OrganizationRole::Owner);

    $this->actingAs($user)->get("/{$project->key}/board")->assertInertia(fn ($page) => $page->where('buildStatus', true));
    $this->actingAs($stranger)->get('/issues/board')->assertInertia(fn ($page) => $page->where('buildStatus', false));

    config()->set('services.github.agent_token', '');
    $this->actingAs($user)->get("/{$project->key}/board")->assertInertia(fn ($page) => $page->where('buildStatus', false));
});

describe('badges', function () {
    /**
     * @return array{0: User, 1: Issue}
     */
    function ticketWithPullRequest(string $sha = 'head1'): array
    {
        [, $user, $project] = buildStatusSetup();
        $issue = buildTicket($project);
        PullRequest::factory()->for($issue)->create(['repository' => 'acme/app', 'head_sha' => $sha, 'state' => PullRequestState::Open]);

        return [$user, $issue];
    }

    it('shows the agent run while one builds the ticket', function (string $status, string $state) {
        [$user, $issue] = ticketWithPullRequest();
        $issue->recordActivity('agent_started', ['url' => 'https://github.com/acme/app/actions/runs/5', 'run_id' => 5, 'repository' => 'acme/app']);
        fakeGitHub([
            $status === 'queued' ? 'queued' : 'running' => [ghRun(5, ['name' => 'claude-ticket', 'path' => '.github/workflows/claude-ticket.yml', 'status' => $status])],
            'recent' => [ghRun(6, ['head_sha' => 'head1', 'status' => 'completed', 'conclusion' => 'success'])],
        ]);

        $this->actingAs($user)
            ->getJson('/build-status/badges')
            ->assertJsonPath("badges.{$issue->identifier}", ['state' => $state, 'url' => 'https://github.com/acme/app/actions/runs/5', 'repository' => 'acme/app']);
    })->with([
        ['in_progress', 'agent_running'],
        ['queued', 'agent_queued'],
    ]);

    it('shows the state of ci on the pull request\'s last commit', function (array $run, string $state) {
        [$user, $issue] = ticketWithPullRequest();
        fakeGitHub(['recent' => [ghRun(7, ['head_sha' => 'head1', ...$run])]]);

        $this->actingAs($user)
            ->getJson('/build-status/badges')
            ->assertJsonPath("badges.{$issue->identifier}.state", $state);
    })->with([
        'queued' => [['status' => 'queued'], 'ci_queued'],
        'waiting on another run' => [['status' => 'pending'], 'ci_queued'],
        'running' => [['status' => 'in_progress'], 'ci_running'],
        'green' => [['status' => 'completed', 'conclusion' => 'success'], 'ci_green'],
        'failed' => [['status' => 'completed', 'conclusion' => 'failure'], 'ci_failed'],
        'timed out' => [['status' => 'completed', 'conclusion' => 'timed_out'], 'ci_failed'],
    ]);

    it('prefers the dispatched ci run over the skipped and newer automatic ones', function () {
        [$user, $issue] = ticketWithPullRequest();
        fakeGitHub(['recent' => [
            ghRun(12, ['head_sha' => 'head1', 'event' => 'pull_request', 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-12-17T11:00:00Z']),
            ghRun(11, ['head_sha' => 'head1', 'event' => 'pull_request', 'status' => 'completed', 'conclusion' => 'skipped', 'created_at' => '2026-12-17T10:30:00Z']),
            ghRun(10, ['head_sha' => 'head1', 'event' => 'workflow_dispatch', 'status' => 'completed', 'conclusion' => 'success', 'created_at' => '2026-12-17T10:00:00Z']),
            ghRun(9, ['head_sha' => 'head1', 'event' => 'workflow_dispatch', 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-12-17T09:00:00Z']),
        ]]);

        $this->actingAs($user)
            ->getJson('/build-status/badges')
            ->assertJsonPath("badges.{$issue->identifier}.state", 'ci_green')
            ->assertJsonPath("badges.{$issue->identifier}.url", 'https://github.com/acme/app/actions/runs/10');
    });

    it('falls back to an automatic run that did not end skipped or cancelled', function () {
        [$user, $issue] = ticketWithPullRequest();
        fakeGitHub(['recent' => [
            ghRun(14, ['head_sha' => 'head1', 'event' => 'pull_request', 'status' => 'completed', 'conclusion' => 'cancelled', 'created_at' => '2026-12-17T11:00:00Z']),
            ghRun(13, ['head_sha' => 'head1', 'event' => 'pull_request', 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-12-17T10:00:00Z']),
        ]]);

        $this->actingAs($user)
            ->getJson('/build-status/badges')
            ->assertJsonPath("badges.{$issue->identifier}.state", 'ci_failed');
    });

    it('gives no badge for runs on another commit, another workflow or a closed pull request', function () {
        [$user, $issue] = ticketWithPullRequest();
        $closed = buildTicket($issue->project, 'Closed one');
        PullRequest::factory()->for($closed)->create(['repository' => 'acme/app', 'head_sha' => 'head2', 'state' => PullRequestState::Merged]);
        fakeGitHub(['recent' => [
            ghRun(16, ['head_sha' => 'old', 'status' => 'in_progress']),
            ghRun(17, ['head_sha' => 'head1', 'path' => '.github/workflows/docs.yml', 'status' => 'in_progress']),
            ghRun(18, ['head_sha' => 'head2', 'status' => 'in_progress']),
        ]]);

        $this->actingAs($user)
            ->getJson('/build-status/badges')
            ->assertExactJson(['fetchedAt' => app(BuildStatusSnapshotAction::class)->handle()['fetchedAt'], 'badges' => []]);
    });
});
