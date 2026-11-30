<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Models\Commit;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

function githubEvent(string $event, array $payload)
{
    $body = json_encode($payload);

    return test()->postJson('/api/webhooks/github', $payload, [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', (string) $body, 'test-secret'),
        'X-GitHub-Event' => $event,
    ]);
}

function openedPullRequest(Issue $issue, ?string $repository): array
{
    return array_filter([
        'action' => 'opened',
        'repository' => $repository === null ? null : ['full_name' => $repository],
        'pull_request' => [
            'head' => ['ref' => $issue->branch_name],
            'html_url' => 'https://github.com/'.($repository ?? 'someone/else').'/pull/7',
            'merged' => false,
        ],
    ], fn ($value) => $value !== null);
}

/**
 * THI in one organization with its own repo, INFRA as a sibling project with
 * the infra repo, and OUT in another organization with an outside repo.
 *
 * @return Issue the THI issue under test
 */
function scopedIssue(): Issue
{
    $organization = Organization::factory()->create();
    $team = Project::factory()->create([
        'key' => 'THI',
        'organization_id' => $organization->id,
        'github_repos' => ['Acme/app'],
    ]);
    Project::factory()->create([
        'key' => 'INFRA',
        'organization_id' => $organization->id,
        'github_repos' => ['https://github.com/Acme/infra/'],
    ]);
    Project::factory()->create([
        'key' => 'OUT',
        'organization_id' => Organization::factory()->create()->id,
        'github_repos' => ['outsider/repo'],
    ]);

    return (new CreateIssueAction)->handle($team, 'An issue', IssueType::Feature);
}

it('applies a pull request event from a repository linked to a project in the organization', function (string $repository) {
    $issue = scopedIssue();

    githubEvent('pull_request', openedPullRequest($issue, $repository))->assertNoContent();

    expect($issue->fresh()->status)->toBe(IssueStatus::InReview);
})->with([
    'the issue project repo' => 'Acme/app',
    'a sibling project repo given as a URL' => 'Acme/infra',
    'different letter case' => 'acme/APP',
]);

it('ignores a pull request event from a repository outside the organization', function (?string $repository) {
    $issue = scopedIssue();

    githubEvent('pull_request', openedPullRequest($issue, $repository))->assertNoContent();

    expect($issue->fresh())
        ->status->toBe(IssueStatus::Backlog)
        ->github_pr_url->toBeNull();
})->with([
    'a repo linked in another organization' => 'outsider/repo',
    'a repo linked nowhere' => 'random/fork',
    'no repository in the payload' => null,
]);

it('only records pushed commits from a repository in the organization', function (string $repository, int $expected) {
    $issue = scopedIssue();

    githubEvent('push', [
        'ref' => 'refs/heads/'.$issue->branch_name,
        'repository' => ['full_name' => $repository],
        'commits' => [[
            'id' => str_repeat('a', 40),
            'message' => 'Work',
            'url' => 'https://github.com/'.$repository.'/commit/'.str_repeat('a', 40),
            'timestamp' => '2026-11-30T10:00:00Z',
            'author' => ['name' => 'Dev'],
        ]],
    ])->assertNoContent();

    expect(Commit::query()->where('issue_id', $issue->id)->count())->toBe($expected);
})->with([
    'a sibling project repo' => ['Acme/infra', 1],
    'a repo linked in another organization' => ['outsider/repo', 0],
]);
