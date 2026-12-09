<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Models\AzureSync;
use App\Models\Project;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

function signedPost(string $uri, array $data, string $event)
{
    $data['repository'] ??= ['full_name' => 'acme/tracker'];
    $body = json_encode($data);

    return test()->postJson($uri, $data, [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
        'X-GitHub-Event' => $event,
    ]);
}

it('moves an issue to in_review when its PR is opened', function () {
    $team = Project::factory()->create(['key' => 'THI', 'github_repos' => ['acme/tracker']]);
    $issue = (new CreateIssueAction)->handle($team, 'An issue', IssueType::Feature);

    signedPost('/api/webhooks/github', [
        'action' => 'opened',
        'pull_request' => [
            'head' => ['ref' => $issue->branch_name],
            'html_url' => 'https://github.com/acme/tracker/pull/42',
            'merged' => false,
        ],
    ], 'pull_request')->assertNoContent();

    expect($issue->fresh())
        ->status->toBe(IssueStatus::InReview)
        ->github_pr_url->toBe('https://github.com/acme/tracker/pull/42');
});

it('moves an issue to done and stamps closed_at when its PR is merged', function () {
    $team = Project::factory()->create(['key' => 'THI', 'github_repos' => ['acme/tracker']]);
    $issue = (new CreateIssueAction)->handle($team, 'An issue', IssueType::Feature);

    signedPost('/api/webhooks/github', [
        'action' => 'closed',
        'pull_request' => [
            'head' => ['ref' => $issue->branch_name],
            'html_url' => 'https://github.com/acme/tracker/pull/42',
            'merged' => true,
        ],
    ], 'pull_request')->assertNoContent();

    expect($issue->fresh())
        ->status->toBe(IssueStatus::Done)
        ->closed_at->not->toBeNull();
});

it('does not change status when a PR is closed without merging', function () {
    $team = Project::factory()->create(['key' => 'THI', 'github_repos' => ['acme/tracker']]);
    $issue = (new CreateIssueAction)->handle($team, 'An issue', IssueType::Feature);

    signedPost('/api/webhooks/github', [
        'action' => 'closed',
        'pull_request' => [
            'head' => ['ref' => $issue->branch_name],
            'html_url' => 'https://github.com/acme/tracker/pull/42',
            'merged' => false,
        ],
    ], 'pull_request')->assertNoContent();

    expect($issue->fresh()->status)->toBe(IssueStatus::Backlog);
});

it('no-ops when the branch name does not match any issue', function () {
    signedPost('/api/webhooks/github', [
        'action' => 'opened',
        'pull_request' => [
            'head' => ['ref' => 'some-random-branch'],
            'html_url' => 'https://github.com/acme/tracker/pull/42',
            'merged' => false,
        ],
    ], 'pull_request')->assertNoContent();
});

it('no-ops on a matched branch belonging to a nonexistent issue number', function () {
    Project::factory()->create(['key' => 'THI']);

    signedPost('/api/webhooks/github', [
        'action' => 'opened',
        'pull_request' => [
            'head' => ['ref' => 'feature/THI-999-does-not-exist'],
            'html_url' => 'https://github.com/acme/tracker/pull/42',
            'merged' => false,
        ],
    ], 'pull_request')->assertNoContent();
});

it('ignores non-pull_request events like ping', function () {
    $team = Project::factory()->create(['key' => 'THI', 'github_repos' => ['acme/tracker']]);
    $issue = (new CreateIssueAction)->handle($team, 'An issue', IssueType::Feature);

    signedPost('/api/webhooks/github', [
        'zen' => 'Responsive is better than fast.',
    ], 'ping')->assertNoContent();

    expect($issue->fresh()->status)->toBe(IssueStatus::Backlog);
});

it('moves an Azure-synced ticket on a pull request from the branch named after its work item', function () {
    $project = Project::factory()->create(['key' => 'PB', 'github_repos' => ['acme/tracker']]);
    $issue = (new CreateIssueAction)->handle($project, 'Sign in with OIDC', IssueType::Feature);
    $issue->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '7'])->saveQuietly();

    $event = fn (string $action, bool $merged) => signedPost('/api/webhooks/github', [
        'action' => $action,
        'pull_request' => [
            'head' => ['ref' => 'feature/AB7-oidc-providers'],
            'html_url' => 'https://github.com/acme/tracker/pull/37',
            'merged' => $merged,
        ],
    ], 'pull_request')->assertNoContent();

    $event('opened', false);
    expect($issue->fresh()->status)->toBe(IssueStatus::InReview);

    $event('closed', true);
    expect($issue->fresh())
        ->status->toBe(IssueStatus::Done)
        ->github_pr_url->toBe('https://github.com/acme/tracker/pull/37');
});

it('only moves the Azure-synced ticket whose organization links the repository', function () {
    $elsewhere = Project::factory()->create(['key' => 'OTH', 'github_repos' => ['other/repo']]);
    $theirs = (new CreateIssueAction)->handle($elsewhere, 'Same work item number', IssueType::Feature);
    $theirs->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '7'])->saveQuietly();
    $project = Project::factory()->create(['key' => 'PB', 'github_repos' => ['acme/tracker']]);
    $ours = (new CreateIssueAction)->handle($project, 'Sign in with OIDC', IssueType::Feature);
    $ours->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '7'])->saveQuietly();
    $plain = (new CreateIssueAction)->handle($project, 'Not from Azure', IssueType::Feature);
    $plain->forceFill(['external_ref' => '8'])->saveQuietly();

    foreach (['feature/AB7-oidc', 'fix/AB8-not-azure'] as $branch) {
        signedPost('/api/webhooks/github', [
            'action' => 'opened',
            'pull_request' => ['head' => ['ref' => $branch], 'html_url' => 'https://github.com/acme/tracker/pull/1', 'merged' => false],
        ], 'pull_request')->assertNoContent();
    }

    expect($ours->fresh()->status)->toBe(IssueStatus::InReview)
        ->and($theirs->fresh()->status)->not->toBe(IssueStatus::InReview)
        ->and($plain->fresh()->status)->not->toBe(IssueStatus::InReview);
});
