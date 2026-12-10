<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\Project;
use App\Models\PullRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

/**
 * A pull_request webhook for the issue's branch, signed like GitHub signs it.
 *
 * @param  array<string, mixed>  $pullRequest
 */
function pullRequestEvent(Issue $issue, string $action, array $pullRequest = [], string $repository = 'Acme/Tracker'): TestResponse
{
    $data = [
        'action' => $action,
        'repository' => ['full_name' => $repository],
        'pull_request' => [
            'number' => 42,
            'title' => 'Export the board',
            'state' => 'open',
            'draft' => false,
            'merged' => false,
            'head' => ['ref' => $issue->branch_name],
            'html_url' => 'https://github.com/Acme/Tracker/pull/42',
            ...$pullRequest,
        ],
    ];

    return test()->postJson('/api/webhooks/github', $data, [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', (string) json_encode($data), 'test-secret'),
        'X-GitHub-Event' => 'pull_request',
    ]);
}

function trackedIssue(): Issue
{
    $project = Project::factory()->create(['key' => 'THI', 'github_repos' => ['acme/tracker', 'acme/admin']]);

    return (new CreateIssueAction)->handle($project, 'Export the board', IssueType::Feature);
}

it('records each state GitHub reports for a pull request', function (string $action, array $pullRequest, PullRequestState $state) {
    $issue = trackedIssue();

    pullRequestEvent($issue, $action, $pullRequest)->assertNoContent();

    expect(PullRequest::query()->sole())
        ->issue_id->toBe($issue->id)
        ->repository->toBe('acme/tracker')
        ->number->toBe(42)
        ->url->toBe('https://github.com/Acme/Tracker/pull/42')
        ->title->toBe('Export the board')
        ->state->toBe($state);
})->with([
    'opened' => ['opened', [], PullRequestState::Open],
    'opened as a draft' => ['opened', ['draft' => true], PullRequestState::Draft],
    'turned into a draft' => ['converted_to_draft', ['draft' => true], PullRequestState::Draft],
    'ready for review' => ['ready_for_review', ['draft' => false], PullRequestState::Open],
    'closed without merging' => ['closed', ['state' => 'closed'], PullRequestState::Closed],
    'merged' => ['closed', ['state' => 'closed', 'merged' => true], PullRequestState::Merged],
    'closed while a draft' => ['closed', ['state' => 'closed', 'draft' => true], PullRequestState::Closed],
]);

it('keeps one row per pull request and follows it through its life', function () {
    $issue = trackedIssue();

    pullRequestEvent($issue, 'opened', ['draft' => true]);
    pullRequestEvent($issue, 'ready_for_review');
    pullRequestEvent($issue, 'edited', ['title' => 'Export the board to PDF']);
    pullRequestEvent($issue, 'closed', ['state' => 'closed', 'merged' => true, 'title' => 'Export the board to PDF']);

    expect(PullRequest::query()->sole())
        ->state->toBe(PullRequestState::Merged)
        ->title->toBe('Export the board to PDF');
});

it('keeps a merged pull request merged when an older event arrives late', function () {
    $issue = trackedIssue();

    pullRequestEvent($issue, 'closed', ['state' => 'closed', 'merged' => true]);
    pullRequestEvent($issue, 'synchronize', ['title' => 'Export the board, late']);

    expect(PullRequest::query()->sole())
        ->state->toBe(PullRequestState::Merged)
        ->title->toBe('Export the board, late');
});

it('keeps a pull request per repository', function () {
    $issue = trackedIssue();

    pullRequestEvent($issue, 'opened');
    pullRequestEvent($issue, 'opened', ['html_url' => 'https://github.com/Acme/Admin/pull/42'], 'Acme/Admin');

    expect($issue->pullRequests()->pluck('repository')->all())->toBe(['acme/tracker', 'acme/admin']);
});

it('records nothing without a number or link', function (array $pullRequest) {
    $issue = trackedIssue();

    pullRequestEvent($issue, 'opened', $pullRequest)->assertNoContent();

    expect(PullRequest::query()->count())->toBe(0)
        ->and($issue->fresh()->status)->toBe(IssueStatus::InReview);
})->with([
    'no number' => [['number' => null]],
    'no link' => [['html_url' => null]],
]);

it('keeps a title GitHub did not send as empty', function () {
    $issue = trackedIssue();

    pullRequestEvent($issue, 'opened', ['title' => null]);

    expect(PullRequest::query()->sole()->title)->toBeNull();
});

it('shows the pull requests with their state on the issue page', function () {
    $issue = trackedIssue();
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/tracker', 'number' => 7, 'url' => 'https://github.com/acme/tracker/pull/7', 'title' => 'First', 'state' => PullRequestState::Merged]);
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/admin', 'number' => 3, 'url' => 'https://github.com/acme/admin/pull/3', 'title' => null, 'state' => null]);

    $this->actingAs(member($issue->project))
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page->where('issue.pullRequests', [
            ['repository' => 'acme/tracker', 'number' => 7, 'url' => 'https://github.com/acme/tracker/pull/7', 'title' => 'First', 'state' => 'merged'],
            ['repository' => 'acme/admin', 'number' => 3, 'url' => 'https://github.com/acme/admin/pull/3', 'title' => null, 'state' => null],
        ]));
});

it('leaves pull requests off the board and the list', function (string $url) {
    $issue = trackedIssue();
    PullRequest::factory()->for($issue)->create();

    $this->actingAs(member($issue->project))
        ->get($url)
        ->assertInertia(fn ($page) => $page->where('issues.0.pullRequests', null));
})->with(['board' => '/issues/board', 'list' => '/issues']);

it('sends the pull requests in the API', function () {
    $issue = trackedIssue();
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/tracker', 'number' => 7, 'url' => 'https://github.com/acme/tracker/pull/7', 'title' => 'First', 'state' => PullRequestState::Draft]);
    $user = member($issue->project);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/issues/{$issue->identifier}")
        ->assertOk()
        ->assertJsonPath('pull_requests', [
            ['repository' => 'acme/tracker', 'number' => 7, 'url' => 'https://github.com/acme/tracker/pull/7', 'title' => 'First', 'state' => 'draft'],
        ]);
});

it('rebuilds pull requests from the timeline', function () {
    $open = trackedIssue();
    $done = (new CreateIssueAction)->handle($open->project, 'Shipped', IssueType::Feature);
    $done->forceFill(['status' => IssueStatus::Done])->saveQuietly();
    $abandoned = (new CreateIssueAction)->handle($open->project, 'Old one', IssueType::Feature);
    $abandoned->forceFill(['status' => IssueStatus::Done])->saveQuietly();
    $moved = (new CreateIssueAction)->handle($open->project, 'Took it over', IssueType::Feature);

    $open->recordActivity('pr_opened', ['url' => 'https://github.com/Acme/Tracker/pull/1']);
    $done->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/2']);
    $done->recordActivity('pr_merged', ['url' => 'https://github.com/acme/tracker/pull/2', 'repository' => 'acme/tracker']);
    $abandoned->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/3']);
    $open->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/4']);
    $moved->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/4']);
    $open->recordActivity('pr_opened', ['url' => 'https://gitlab.example/merge_requests/5']);
    $open->recordActivity('pr_opened');

    (require database_path('migrations/2026_12_15_000002_backfill_pull_requests_from_activity.php'))->up();

    expect(PullRequest::query()->orderBy('number')->get()->map(fn (PullRequest $pr): array => [$pr->issue_id, $pr->repository, $pr->number, $pr->state?->value])->all())->toBe([
        [$open->id, 'acme/tracker', 1, 'open'],
        [$done->id, 'acme/tracker', 2, 'merged'],
        [$abandoned->id, 'acme/tracker', 3, null],
        [$moved->id, 'acme/tracker', 4, 'open'],
    ]);
});

it('judges a pull request that moved tickets by the ticket it ends on', function () {
    $open = trackedIssue();
    $done = (new CreateIssueAction)->handle($open->project, 'Shipped', IssueType::Feature);
    $done->forceFill(['status' => IssueStatus::Done])->saveQuietly();

    $open->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/1']);
    $done->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/1']);
    $done->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/2']);
    $open->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/2']);

    (require database_path('migrations/2026_12_15_000002_backfill_pull_requests_from_activity.php'))->up();

    expect(PullRequest::query()->orderBy('number')->get()->map(fn (PullRequest $pr): array => [$pr->issue_id, $pr->number, $pr->state?->value])->all())->toBe([
        [$done->id, 1, null],
        [$open->id, 2, 'open'],
    ]);
});

it('leaves pull requests the webhook already recorded alone when rebuilding', function () {
    $issue = trackedIssue();
    PullRequest::factory()->for($issue)->create(['repository' => 'acme/tracker', 'number' => 1, 'state' => PullRequestState::Closed]);
    $issue->recordActivity('pr_opened', ['url' => 'https://github.com/acme/tracker/pull/1']);

    (require database_path('migrations/2026_12_15_000002_backfill_pull_requests_from_activity.php'))->up();

    expect(PullRequest::query()->sole()->state)->toBe(PullRequestState::Closed);
});

it('deletes a ticket\'s pull requests with it', function () {
    $issue = trackedIssue();
    PullRequest::factory()->for($issue)->create();

    DB::table('issues')->where('id', $issue->id)->delete();

    expect(PullRequest::query()->count())->toBe(0);
});
