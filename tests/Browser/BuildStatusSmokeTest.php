<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\PullRequest;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A trusted organization with tickets building and in ci, and GitHub faked
 * with busy, idle and offline runners and runs in every state.
 *
 * @return array{0: User, 1: array<string, Issue>}
 */
function seedBuildStatus(bool $orgRunners = true): array
{
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    trustForDocsSync($organization);
    config()->set('services.github.agent_token', 'test-token');
    config()->set('services.github.build_status_repositories', '');
    $project = projectInOrganization($organization, $user, ['key' => 'PB', 'name' => 'Personable', 'github_repos' => ['acme/app', 'acme/admin']]);
    $issues = [];

    foreach (['agent' => 'Candidate profile: matching vacancies', 'running' => 'Vacancy search filters', 'queued' => 'Fix date picker on Safari', 'failed' => 'Admin: export applications', 'green' => 'Onboarding steps'] as $name => $title) {
        $issues[$name] = (new CreateIssueAction)->handle($project, $title, IssueType::Feature);
    }

    foreach (['running' => 'app', 'queued' => 'app', 'failed' => 'admin', 'green' => 'admin'] as $name => $repo) {
        PullRequest::factory()->for($issues[$name])->create(['repository' => "acme/{$repo}", 'head_sha' => "head-{$name}", 'state' => PullRequestState::Open]);
    }

    $issues['agent']->recordActivity('agent_started', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'repository' => 'acme/app']);

    $at = fn (int $minutesAgo): string => now()->subMinutes($minutesAgo)->toIso8601ZuluString();
    $run = fn (string $repo, int $id, array $overrides): array => [
        'id' => $id, 'name' => 'ci', 'path' => '.github/workflows/ci.yml', 'event' => 'workflow_dispatch', 'status' => 'queued', 'conclusion' => null,
        'head_branch' => 'main', 'head_sha' => "sha{$id}", 'pull_requests' => [], 'html_url' => "https://github.com/acme/{$repo}/actions/runs/{$id}",
        'created_at' => $at(5), 'run_started_at' => $at(5), 'updated_at' => $at(1), ...$overrides,
    ];
    $branch = fn (string $name): string => 'feature/'.$issues[$name]->identifier.'-change';
    $runs = [
        'app' => [
            $run('app', 1, ['name' => 'claude-ticket', 'path' => '.github/workflows/claude-ticket.yml', 'status' => 'in_progress', 'created_at' => $at(38), 'run_started_at' => $at(37)]),
            $run('app', 2, ['status' => 'in_progress', 'head_branch' => $branch('running'), 'head_sha' => 'head-running', 'pull_requests' => [['number' => 41]], 'created_at' => $at(9), 'run_started_at' => $at(6)]),
            $run('app', 3, ['head_branch' => $branch('queued'), 'head_sha' => 'head-queued', 'pull_requests' => [['number' => 44]], 'created_at' => $at(14)]),
            $run('app', 4, ['status' => 'pending', 'event' => 'push', 'created_at' => $at(3)]),
        ],
        'admin' => [
            $run('admin', 5, ['status' => 'completed', 'conclusion' => 'failure', 'head_branch' => $branch('failed'), 'head_sha' => 'head-failed', 'created_at' => $at(50)]),
            $run('admin', 6, ['status' => 'completed', 'conclusion' => 'success', 'head_branch' => $branch('green'), 'head_sha' => 'head-green', 'created_at' => $at(70)]),
        ],
    ];
    $runner = fn (int $id, string $name, bool $online, bool $busy, string $label): array => ['id' => $id, 'name' => $name, 'status' => $online ? 'online' : 'offline', 'busy' => $busy, 'labels' => [['name' => 'self-hosted'], ['name' => $label]]];
    $jobs = [
        1 => [['id' => 10, 'run_id' => 1, 'name' => 'build', 'status' => 'in_progress', 'runner_name' => 'agent-app-14', 'html_url' => 'https://github.com/acme/app/actions/runs/1/job/10', 'started_at' => $at(36)]],
        2 => [
            ['id' => 20, 'run_id' => 2, 'name' => 'verify', 'status' => 'in_progress', 'runner_name' => 'ci-org-212', 'html_url' => 'https://github.com/acme/app/actions/runs/2/job/20', 'started_at' => $at(6)],
            ['id' => 21, 'run_id' => 2, 'name' => 'screenshots', 'status' => 'queued', 'runner_name' => null],
        ],
    ];

    Http::fake(function (Request $request) use ($runs, $runner, $jobs, $orgRunners) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match (true) {
            $path === '/orgs/acme/actions/runners' && ! $orgRunners => Http::response(['message' => 'Resource not accessible by personal access token'], 403),
            $path === '/orgs/acme/actions/runners' => Http::response(['runners' => [
                $runner(1, 'ci-org-212', true, true, 'personable-vm'),
                $runner(2, 'ci-org-213', true, false, 'personable-vm'),
                $runner(3, 'agent-app-14', true, true, 'personable-agent'),
                $runner(4, 'ci-infra-7', false, false, 'personable-infra'),
            ]]),
            str_ends_with($path, '/actions/runners') => Http::response(['runners' => []]),
            preg_match('#/actions/runs/(\d+)/jobs$#', $path, $m) === 1 => Http::response(['jobs' => $jobs[(int) $m[1]] ?? []]),
            preg_match('#^/repos/acme/([^/]+)/actions/runs$#', $path, $m) === 1 => Http::response(['workflow_runs' => array_values(array_filter(
                $runs[$m[1]] ?? [],
                fn (array $run): bool => ! isset($query['status']) || $run['status'] === $query['status'],
            ))]),
            default => Http::response([], 404),
        };
    });

    return [$user, $issues];
}

it('shows the runners and the runs that have not ended', function () {
    [$user, $issues] = seedBuildStatus();
    $this->actingAs($user);

    visit('/build-status')
        ->resize(1280, 1000)
        ->assertSee('Build server')
        ->assertSee('agent-app-14')
        ->assertSee('claude-ticket · build')
        ->assertSee($issues['agent']->identifier)
        ->assertSee('Offline')
        ->assertSee('Waiting for another run')
        ->assertSee('1 job waiting for a runner')
        ->assertNoJavascriptErrors()
        ->screenshot(filename: 'build-status');
});

it('shows each card\'s build badge on the board and links the build status', function () {
    [$user] = seedBuildStatus();
    $this->actingAs($user);

    visit('/PB/board')
        ->resize(1440, 900)
        ->assertSee('Build server')
        ->assertSee('Agent running')
        ->assertSee('CI running')
        ->assertSee('CI queued')
        ->assertSee('CI failed')
        ->assertSee('CI green')
        ->assertNoJavascriptErrors()
        ->screenshot(filename: 'build-badges');
});

it('names the permission the agent token lacks', function () {
    [$user] = seedBuildStatus(orgRunners: false);
    $this->actingAs($user);

    visit('/build-status')
        ->resize(1280, 700)
        ->assertSee('acme (organization runners)')
        ->assertSee('Self-hosted runners: Read')
        ->assertNoJavascriptErrors()
        ->screenshot(filename: 'build-status-permission');
});
