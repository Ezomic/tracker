<?php

declare(strict_types=1);

use App\Support\BuildStatus\BuildStatusParser;

it('reads runners with their state and label names', function () {
    $runners = BuildStatusParser::runners(['total_count' => 2, 'runners' => [
        ['id' => 7, 'name' => 'ci-org-3', 'os' => 'Linux', 'status' => 'online', 'busy' => true, 'labels' => [['id' => 1, 'name' => 'self-hosted', 'type' => 'read-only'], ['id' => 2, 'name' => 'personable-vm', 'type' => 'custom']]],
        ['id' => 8, 'name' => 'agent-app-1', 'status' => 'offline', 'busy' => false, 'labels' => []],
        'not a runner',
    ]], 'acme/app');

    expect($runners)->toBe([
        ['id' => 7, 'name' => 'ci-org-3', 'scope' => 'acme/app', 'online' => true, 'busy' => true, 'labels' => ['self-hosted', 'personable-vm']],
        ['id' => 8, 'name' => 'agent-app-1', 'scope' => 'acme/app', 'online' => false, 'busy' => false, 'labels' => []],
    ]);
});

it('reads no runners from an answer of another shape', function (mixed $body) {
    expect(BuildStatusParser::runners($body, 'organization'))->toBe([]);
})->with([null, 'text', [[]], [['runners' => 'none']]]);

it('reads runs with their branch, pull requests and times', function () {
    $runs = BuildStatusParser::runs(['workflow_runs' => [
        [
            'id' => 11, 'name' => 'ci', 'path' => '.github/workflows/ci.yml', 'event' => 'workflow_dispatch',
            'status' => 'queued', 'conclusion' => null, 'head_branch' => 'feature/AB41-PB38-export', 'head_sha' => 'abc',
            'pull_requests' => [['number' => 5], ['number' => 'x']], 'html_url' => 'https://github.com/Acme/App/actions/runs/11',
            'created_at' => '2026-12-17T10:00:00Z', 'run_started_at' => '2026-12-17T10:00:01Z', 'updated_at' => '2026-12-17T10:00:02Z',
        ],
        ['name' => 'no id'],
        ['id' => 12],
    ]], 'Acme/App');

    expect($runs)->toHaveCount(2)
        ->and($runs[0])->toBe([
            'id' => 11, 'repository' => 'acme/app', 'workflow' => 'ci', 'path' => '.github/workflows/ci.yml', 'event' => 'workflow_dispatch',
            'status' => 'queued', 'conclusion' => null, 'branch' => 'feature/AB41-PB38-export', 'sha' => 'abc', 'pullRequests' => [5],
            'url' => 'https://github.com/Acme/App/actions/runs/11', 'createdAt' => '2026-12-17T10:00:00Z', 'startedAt' => '2026-12-17T10:00:01Z', 'updatedAt' => '2026-12-17T10:00:02Z',
        ])
        ->and($runs[1])->toMatchArray(['id' => 12, 'workflow' => '', 'status' => '', 'conclusion' => null, 'pullRequests' => [], 'startedAt' => null]);
});

it('reads jobs with the runner that took them', function () {
    expect(BuildStatusParser::jobs(['jobs' => [
        ['id' => 3, 'run_id' => 11, 'name' => 'verify', 'status' => 'in_progress', 'conclusion' => null, 'runner_name' => 'ci-org-3', 'html_url' => 'https://github.com/acme/app/actions/runs/11/job/3', 'created_at' => '2026-12-17T10:00:00Z', 'started_at' => '2026-12-17T10:01:00Z'],
        ['id' => 4, 'run_id' => 11, 'name' => 'report', 'status' => 'queued', 'runner_name' => '', 'started_at' => null],
    ]]))->toBe([
        ['id' => 3, 'runId' => 11, 'name' => 'verify', 'status' => 'in_progress', 'conclusion' => null, 'runner' => 'ci-org-3', 'url' => 'https://github.com/acme/app/actions/runs/11/job/3', 'createdAt' => '2026-12-17T10:00:00Z', 'startedAt' => '2026-12-17T10:01:00Z'],
        ['id' => 4, 'runId' => 11, 'name' => 'report', 'status' => 'queued', 'conclusion' => null, 'runner' => null, 'url' => '', 'createdAt' => null, 'startedAt' => null],
    ]);
});

it('finds the ticket keys at the start of a branch name', function (string $branch, array $keys) {
    expect(BuildStatusParser::ticketKeys($branch))->toBe($keys);
})->with([
    'azure work item and ticket' => ['feature/AB41-PB38-export-csv', ['AB-41', 'PB-38']],
    'ticket with a dash' => ['fix/PB-12-login', ['PB-12']],
    'lower case is a slug, not a key' => ['feature/pb-7-x', []],
    'key only' => ['feature/PB-7', ['PB-7']],
    'no prefix folder' => ['PB-9-quick', ['PB-9']],
    'number in the slug is not a key' => ['feature/PB-31-step2-done', ['PB-31']],
    'upper case word after the key' => ['feature/PB-31-V2-api', ['PB-31', 'V-2']],
    'slug word that starts with a digit' => ['feature/PB-31-2fa', ['PB-31']],
    'no key' => ['main', []],
    'dependabot' => ['dependabot/npm_and_yarn/vite-6.0.1', []],
]);

it('tells runs that have not ended from those that have', function (string $status, bool $live) {
    expect(BuildStatusParser::isLive($status))->toBe($live);
})->with([
    ['queued', true], ['in_progress', true], ['waiting', true], ['pending', true], ['requested', true],
    ['completed', false], ['', false],
]);
