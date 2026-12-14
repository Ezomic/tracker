<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Enums\PullRequestState;
use App\Models\GithubPullRequestPoll;
use App\Models\Project;
use App\Models\PullRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const POLLED_REPO = 'Kami662/CastleAttack';

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret', 'services.github.agent_token' => null]);
    [$organization, $this->user] = organizationWith(OrganizationRole::Owner);
    $this->project = projectInOrganization($organization, $this->user, [
        'key' => 'CAST',
        'github_repos' => ['https://github.com/'.POLLED_REPO],
    ]);
    $this->project->forceFill(['github_token' => 'ghp-castle'])->save();
    $this->issue = (new CreateIssueAction)->handle($this->project, 'Restless dead deck', IssueType::Feature);
    $this->pulls = [];
    $this->githubStatus = 200;

    Http::fake(fn (Request $request) => str_contains(strtolower($request->url()), '/repos/kami662/castleattack/pulls')
        ? Http::response($this->pulls, $this->githubStatus)
        : Http::response([], 404));
});

/**
 * A pull request as GitHub's list endpoint gives it.
 *
 * @return array<string, mixed>
 */
function polledPull(string $branch, string $state = 'open', ?string $updated = null, ?string $mergedAt = null, int $number = 46, ?string $created = null): array
{
    return [
        'number' => $number,
        'html_url' => 'https://github.com/'.POLLED_REPO.'/pull/'.$number,
        'title' => 'Restless dead deck',
        'body' => 'Adds the deck.',
        'state' => $state,
        'draft' => false,
        'merged_at' => $mergedAt,
        'created_at' => $created ?? now()->subDays(3)->toIso8601String(),
        'updated_at' => $updated ?? now()->subHour()->toIso8601String(),
        'head' => ['ref' => $branch, 'sha' => 'abc123'],
    ];
}

function pollPullRequests(): void
{
    test()->artisan('pull-requests:poll')->assertSuccessful();
}

it('links a pull request to the ticket its branch names', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];

    pollPullRequests();

    expect($this->issue->fresh()->github_pr_url)->toBe('https://github.com/Kami662/CastleAttack/pull/46');
    expect(PullRequest::query()->sole())
        ->issue_id->toBe($this->issue->id)
        ->repository->toBe('kami662/castleattack')
        ->state->toBe(PullRequestState::Open);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer ghp-castle')
        && $request['state'] === 'all' && $request['sort'] === 'updated' && $request['direction'] === 'desc');
});

it('ignores pull requests whose branch names no ticket', function () {
    $this->pulls = [
        polledPull('main', number: 1),
        polledPull('feature/CAST-999-gone', number: 2),
        polledPull('feature/OTHER-1-elsewhere', number: 3),
    ];

    pollPullRequests();

    expect(PullRequest::query()->count())->toBe(0);
    expect($this->issue->fresh()->github_pr_url)->toBeNull();
});

it('only links on the first poll: merged pull requests move no ticket', function () {
    $this->issue->forceFill(['status' => IssueStatus::InProgress])->save();
    $this->pulls = [polledPull($this->issue->branch_name, 'closed', mergedAt: now()->subMonth()->toIso8601String())];

    pollPullRequests();

    $issue = $this->issue->fresh();
    expect($issue->status)->toBe(IssueStatus::InProgress)
        ->and($issue->closed_at)->toBeNull()
        ->and($issue->github_pr_url)->toBe('https://github.com/Kami662/CastleAttack/pull/46')
        ->and($issue->activities()->whereIn('type', ['pr_opened', 'pr_merged'])->exists())->toBeFalse()
        ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);
});

it('changes nothing when polled again without a change on GitHub', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();
    $this->issue->forceFill(['status' => IssueStatus::InProgress])->save();
    $activities = $this->issue->activities()->count();
    $updatedAt = PullRequest::query()->sole()->updated_at;

    $this->travel(10)->minutes();
    pollPullRequests();
    pollPullRequests();

    expect($this->issue->fresh()->status)->toBe(IssueStatus::InProgress)
        ->and($this->issue->activities()->count())->toBe($activities)
        ->and(PullRequest::query()->sole()->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('moves the ticket to done when a later poll sees the merge, as the webhook does', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();

    $this->travel(10)->minutes();
    $this->pulls = [polledPull($this->issue->branch_name, 'closed', now()->subMinutes(5)->toIso8601String(), now()->subMinutes(5)->toIso8601String())];
    pollPullRequests();

    $issue = $this->issue->fresh();
    expect($issue->status)->toBe(IssueStatus::Done)
        ->and($issue->closed_at)->not->toBeNull()
        ->and($issue->activities()->where('type', 'pr_merged')->count())->toBe(1)
        ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);

    // Seen again on the next poll: no second merge.
    $this->travel(10)->minutes();
    pollPullRequests();
    expect($issue->activities()->where('type', 'pr_merged')->count())->toBe(1);
});

it('moves the ticket to review when a later poll sees a new pull request', function () {
    pollPullRequests();
    expect(GithubPullRequestPoll::query()->sole()->polled_until)->not->toBeNull();

    $this->travel(10)->minutes();
    $this->pulls = [polledPull($this->issue->branch_name, updated: now()->subMinutes(5)->toIso8601String(), created: now()->subMinutes(5)->toIso8601String())];
    pollPullRequests();

    expect($this->issue->fresh())
        ->status->toBe(IssueStatus::InReview)
        ->github_pr_url->toBe('https://github.com/Kami662/CastleAttack/pull/46');
});

it('leaves a change the webhook may still bring to the next poll', function () {
    pollPullRequests();

    $this->travel(10)->minutes();
    $this->pulls = [polledPull($this->issue->branch_name, updated: now()->subSeconds(30)->toIso8601String(), created: now()->subSeconds(30)->toIso8601String())];
    pollPullRequests();
    expect($this->issue->fresh()->status)->toBe(IssueStatus::Backlog);

    $this->travel(5)->minutes();
    pollPullRequests();
    expect($this->issue->fresh()->status)->toBe(IssueStatus::InReview);
});

it('does not act again on a merge the webhook already brought', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();

    $merged = polledPull($this->issue->branch_name, 'closed', now()->toIso8601String(), now()->toIso8601String());
    $body = ['action' => 'closed', 'pull_request' => $merged + ['merged' => true], 'repository' => ['full_name' => POLLED_REPO]];
    $this->postJson('/api/webhooks/github', $body, [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', (string) json_encode($body), 'test-secret'),
        'X-GitHub-Event' => 'pull_request',
    ])->assertNoContent();
    expect($this->issue->fresh()->status)->toBe(IssueStatus::Done);

    // Someone reopens the ticket; the poll that then sees the merge leaves it.
    $this->issue->forceFill(['status' => IssueStatus::InProgress, 'closed_at' => null])->save();
    $this->travel(10)->minutes();
    $this->pulls = [$merged];
    pollPullRequests();

    expect($this->issue->fresh()->status)->toBe(IssueStatus::InProgress)
        ->and($this->issue->activities()->where('type', 'pr_merged')->count())->toBe(1);
});

it('does not carry a pull request to a ticket in another organization', function () {
    [$other, $owner] = organizationWith(OrganizationRole::Owner);
    $elsewhere = projectInOrganization($other, $owner, ['key' => 'ELSE', 'github_repos' => [POLLED_REPO]]);
    $foreign = (new CreateIssueAction)->handle($elsewhere, 'Not theirs', IssueType::Feature);
    $this->pulls = [polledPull($foreign->branch_name)];

    pollPullRequests();

    expect(PullRequest::query()->count())->toBe(0)
        ->and($foreign->fresh()->github_pr_url)->toBeNull();
});

it('does not poll a project that has no token it may use', function () {
    $this->project->forceFill(['github_token' => null])->save();
    config(['services.github.agent_token' => 'ghp-shared']);

    pollPullRequests();

    Http::assertNothingSent();
});

it('keeps the reason and starts over from the same point when GitHub refuses', function () {
    $this->githubStatus = 404;

    pollPullRequests();

    expect(GithubPullRequestPoll::query()->sole())
        ->error->toBe('repository_not_found')
        ->polled_until->toBeNull();
});

it('stores the token encrypted and never returns it', function () {
    $this->actingAs($this->user, 'sanctum')
        ->patchJson('/api/projects/CAST', ['name' => 'CastleAttack', 'github_token' => 'ghp-new-token'])
        ->assertOk()
        ->assertJsonPath('hasGithubToken', true)
        ->assertDontSee('ghp-new-token');

    expect($this->project->fresh()->github_token)->toBe('ghp-new-token')
        ->and(DB::table('projects')->where('id', $this->project->id)->value('github_token'))->not->toContain('ghp-new-token');

    // Saving the form with the field left blank keeps it.
    $this->actingAs($this->user)
        ->patch("/projects/{$this->project->id}", ['name' => 'CastleAttack', 'github_token' => ''])
        ->assertRedirect();
    expect($this->project->fresh()->github_token)->toBe('ghp-new-token');

    $this->actingAs($this->user)
        ->get('/projects')
        ->assertDontSee('ghp-new-token')
        ->assertInertia(fn ($page) => $page->where('projects.0.hasGithubToken', true));

    $this->actingAs($this->user)
        ->patch("/projects/{$this->project->id}", ['name' => 'CastleAttack', 'github_token_clear' => '1'])
        ->assertRedirect();
    expect($this->project->fresh()->github_token)->toBeNull();
});

it('polls the trusted organization with the shared agent token', function () {
    config(['services.github.agent_token' => 'ghp-shared']);
    trustForDocsSync($this->project->organization);
    $this->project->forceFill(['github_token' => null])->save();
    $this->pulls = [polledPull($this->issue->branch_name)];

    pollPullRequests();

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer ghp-shared'));
    expect($this->issue->fresh()->github_pr_url)->not->toBeNull();
});

it('handles a merge GitHub delivers twice only once', function () {
    $merged = polledPull($this->issue->branch_name, 'closed', now()->toIso8601String(), now()->toIso8601String());
    $body = ['action' => 'closed', 'pull_request' => $merged + ['merged' => true], 'repository' => ['full_name' => POLLED_REPO]];
    $deliver = fn () => $this->postJson('/api/webhooks/github', $body, [
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', (string) json_encode($body), 'test-secret'),
        'X-GitHub-Event' => 'pull_request',
    ])->assertNoContent();

    $deliver();
    $this->issue->forceFill(['status' => IssueStatus::InProgress, 'closed_at' => null])->save();
    $deliver();

    expect($this->issue->fresh()->status)->toBe(IssueStatus::InProgress)
        ->and($this->issue->activities()->where('type', 'pr_merged')->count())->toBe(1);
});

it('logs a repository it cannot read once, not on every poll', function () {
    Log::spy();
    $this->githubStatus = 404;

    pollPullRequests();
    pollPullRequests();
    pollPullRequests();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'kami662/castleattack') && str_contains($message, 'repository_not_found'));

    $this->githubStatus = 401;
    pollPullRequests();
    Log::shouldHaveReceived('warning')->twice();

    $this->githubStatus = 200;
    pollPullRequests();
    pollPullRequests();
    pollPullRequests();

    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message) => str_contains($message, 'can be polled again'));
    expect(GithubPullRequestPoll::query()->sole()->error)->toBeNull();
});

/**
 * Poll once with nothing on GitHub, so later polls act on what changes.
 */
function startPolling(): void
{
    pollPullRequests();
    test()->travel(10)->minutes();
}

it('keeps what GitHub says about the pull request', function () {
    $pull = polledPull($this->issue->branch_name);
    $pull['draft'] = true;
    $this->pulls = [$pull];

    pollPullRequests();

    expect(PullRequest::query()->sole())
        ->title->toBe('Restless dead deck')
        ->body->toBe('Adds the deck.')
        ->head_sha->toBe('abc123')
        ->state->toBe(PullRequestState::Draft)
        ->url->toBe('https://github.com/Kami662/CastleAttack/pull/46');
});

it('starts the next poll at the newest update it saw', function () {
    $newest = now()->subMinutes(20)->startOfSecond();
    $this->pulls = [
        polledPull($this->issue->branch_name, updated: $newest->toIso8601String(), number: 47),
        polledPull($this->issue->branch_name, updated: now()->subHours(2)->toIso8601String(), number: 46),
    ];

    pollPullRequests();

    expect(GithubPullRequestPoll::query()->sole()->polled_until->equalTo($newest))->toBeTrue()
        ->and(PullRequest::query()->count())->toBe(2);
});

it('reads a repository linked twice only once', function () {
    $this->project->forceFill(['github_repos' => [POLLED_REPO, 'https://github.com/'.POLLED_REPO]])->save();

    pollPullRequests();

    Http::assertSentCount(1);
});

it('links the ticket to the newest of its new pull requests', function () {
    startPolling();
    $this->pulls = [
        polledPull($this->issue->branch_name, updated: now()->subMinutes(4)->toIso8601String(), number: 48, created: now()->subMinutes(5)->toIso8601String()),
        polledPull($this->issue->branch_name, updated: now()->subMinutes(8)->toIso8601String(), number: 47, created: now()->subMinutes(9)->toIso8601String()),
    ];

    pollPullRequests();

    expect($this->issue->fresh()->github_pr_url)->toBe('https://github.com/Kami662/CastleAttack/pull/48')
        ->and(PullRequest::query()->count())->toBe(2);
});

it('still links its own ticket after a pull request for another organization', function () {
    [$other, $owner] = organizationWith(OrganizationRole::Owner);
    $elsewhere = projectInOrganization($other, $owner, ['key' => 'ELSE', 'github_repos' => [POLLED_REPO]]);
    $foreign = (new CreateIssueAction)->handle($elsewhere, 'Not theirs', IssueType::Feature);
    $this->pulls = [
        polledPull($this->issue->branch_name, updated: now()->subMinutes(30)->toIso8601String(), number: 2),
        polledPull($foreign->branch_name, updated: now()->subHours(2)->toIso8601String(), number: 1),
    ];

    pollPullRequests();

    expect(PullRequest::query()->sole()->number)->toBe(2);
});

it('links pull requests for a project outside any organization', function () {
    $loose = Project::factory()->create(['key' => 'SOLO', 'organization_id' => null, 'github_repos' => [POLLED_REPO]]);
    $loose->forceFill(['github_token' => 'ghp-solo'])->save();
    $this->project->forceFill(['github_token' => null])->save();
    $issue = (new CreateIssueAction)->handle($loose, 'Solo work', IssueType::Feature);
    $this->pulls = [polledPull($issue->branch_name, number: 5), polledPull($this->issue->branch_name, number: 6)];

    pollPullRequests();

    expect(PullRequest::query()->sole())->number->toBe(5)->issue_id->toBe($issue->id);
});

it('only links an old pull request a later poll comes across', function () {
    $this->issue->forceFill(['status' => IssueStatus::InProgress])->save();
    startPolling();
    $this->pulls = [polledPull($this->issue->branch_name, 'closed', now()->subMinutes(5)->toIso8601String(), now()->subMinutes(5)->toIso8601String(), created: now()->subMonth()->toIso8601String())];

    pollPullRequests();

    expect($this->issue->fresh())
        ->status->toBe(IssueStatus::InProgress)
        ->github_pr_url->toBe('https://github.com/Kami662/CastleAttack/pull/46');
});

it('records a new pull request closed without merging, and moves nothing', function () {
    startPolling();
    $this->pulls = [polledPull($this->issue->branch_name, 'closed', now()->subMinutes(5)->toIso8601String(), created: now()->subMinutes(6)->toIso8601String())];

    pollPullRequests();

    expect(PullRequest::query()->sole()->state)->toBe(PullRequestState::Closed)
        ->and($this->issue->fresh()->status)->toBe(IssueStatus::Backlog)
        ->and($this->issue->activities()->whereIn('type', ['pr_opened', 'pr_merged'])->exists())->toBeFalse();
});

it('acts on a change of state the way the webhook does', function (string $was, array $now, ?string $activity, PullRequestState $stored) {
    $this->pulls = [array_merge(polledPull($this->issue->branch_name), ['state' => $was === 'closed' ? 'closed' : 'open', 'draft' => $was === 'draft'])];
    pollPullRequests();
    $this->travel(10)->minutes();

    $this->pulls = [array_merge(polledPull($this->issue->branch_name, updated: now()->subMinutes(5)->toIso8601String()), $now)];
    pollPullRequests();

    expect(PullRequest::query()->sole()->state)->toBe($stored)
        ->and($this->issue->activities()->whereIn('type', ['pr_opened', 'pr_merged'])->value('type'))->toBe($activity);
})->with([
    'reopened' => ['closed', ['state' => 'open'], 'pr_opened', PullRequestState::Open],
    'ready for review' => ['draft', ['draft' => false], null, PullRequestState::Open],
    'back to draft' => ['open', ['draft' => true], null, PullRequestState::Draft],
    'closed' => ['open', ['state' => 'closed'], null, PullRequestState::Closed],
]);

it('keeps a new commit on the pull request without acting on it', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();
    $this->travel(10)->minutes();

    $this->pulls = [array_merge(polledPull($this->issue->branch_name, updated: now()->subMinutes(5)->toIso8601String()), ['head' => ['ref' => $this->issue->branch_name, 'sha' => 'def456']])];
    pollPullRequests();

    expect(PullRequest::query()->sole()->head_sha)->toBe('def456')
        ->and($this->issue->fresh()->status)->toBe(IssueStatus::Backlog);
});

it('keeps a new title on the pull request', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();
    $this->travel(10)->minutes();

    $this->pulls = [array_merge(polledPull($this->issue->branch_name, updated: now()->subMinutes(5)->toIso8601String()), ['title' => 'Restless dead deck, part two'])];
    pollPullRequests();

    expect(PullRequest::query()->sole()->title)->toBe('Restless dead deck, part two');
});

it('does not act on a merge of a pull request whose state was never known', function () {
    $this->pulls = [polledPull($this->issue->branch_name)];
    pollPullRequests();
    PullRequest::query()->update(['state' => null]);
    $this->travel(10)->minutes();

    $this->pulls = [polledPull($this->issue->branch_name, 'closed', now()->subMinutes(5)->toIso8601String(), now()->subMinutes(5)->toIso8601String())];
    pollPullRequests();

    expect($this->issue->fresh()->status)->toBe(IssueStatus::Backlog)
        ->and(PullRequest::query()->sole()->state)->toBe(PullRequestState::Merged);
});

it('skips a pull request GitHub gives no update time for', function () {
    $pull = polledPull($this->issue->branch_name);
    $pull['updated_at'] = null;
    $this->pulls = [$pull];

    pollPullRequests();

    expect(PullRequest::query()->count())->toBe(0);
});
