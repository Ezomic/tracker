<?php

declare(strict_types=1);

use App\Actions\ApplyGithubPullRequestEventAction;
use App\Actions\PreparePullRequestReviewAction;
use App\Actions\WatchPullRequestAction;
use App\Enums\ProjectLevel;
use App\Enums\PullRequestState;
use App\Jobs\PreparePullRequestReviewJob;
use App\Jobs\WatchPullRequestJob;
use App\Models\Attachment;
use App\Models\Issue;
use App\Models\PullRequest;
use App\Services\Review\PullRequestSummarizer;
use App\Services\Review\PullRequestSummaryFailed;
use App\Support\PullRequestRisk;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakePullRequestSummarizer;

/** An open pull request of the agent project's ticket, at commit abc. */
function reviewPullRequest(Issue $issue, array $attributes = []): PullRequest
{
    $pullRequest = new PullRequest;
    $pullRequest->forceFill([
        'issue_id' => $issue->id, 'repository' => 'ezomic/tracker', 'number' => 12,
        'url' => 'https://github.com/Ezomic/tracker/pull/12', 'title' => 'TRACK-1 Export', 'state' => PullRequestState::Open,
        'head_sha' => 'abc', 'body' => 'Adds an export button. Needs the owner\'s OK: the button is grey.', ...$attributes,
    ])->save();

    return $pullRequest;
}

/** A zip with the given PNG files, as GitHub serves an artifact. */
function screenshotZip(array $files): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/**
 * GitHub with the given runs on commit abc, a passing main ci run 99, and the artifacts.
 *
 * @param  list<array<string, mixed>>  $runs
 */
function fakeReviewGitHub(array $runs, ?string $prScreenshots = null, ?string $mainScreenshots = null, int $mergeStatus = 200): void
{
    Http::fake([
        'api.github.com/repos/ezomic/tracker/actions/runs?*' => Http::response(['workflow_runs' => $runs]),
        'api.github.com/repos/ezomic/tracker' => Http::response(['default_branch' => 'main']),
        'api.github.com/repos/ezomic/tracker/actions/workflows/ci.yml/runs*' => Http::response(['workflow_runs' => [['id' => 99]]]),
        'api.github.com/repos/ezomic/tracker/actions/runs/7/artifacts*' => Http::response(['artifacts' => $prScreenshots === null ? [] : [['archive_download_url' => 'https://api.github.com/download/7', 'size_in_bytes' => 10]]]),
        'api.github.com/repos/ezomic/tracker/actions/runs/99/artifacts*' => Http::response(['artifacts' => $mainScreenshots === null ? [] : [['archive_download_url' => 'https://api.github.com/download/99', 'size_in_bytes' => 10]]]),
        'api.github.com/download/7' => Http::response($prScreenshots ?? ''),
        'api.github.com/download/99' => Http::response($mainScreenshots ?? ''),
        'api.github.com/repos/ezomic/tracker/pulls/12/merge' => Http::response(['message' => $mergeStatus === 200 ? 'Merged' : 'Base branch was modified.'], $mergeStatus),
        'api.github.com/repos/ezomic/tracker/pulls/12/files*' => Http::response([['filename' => 'app/Export.php', 'changes' => 40], ['filename' => 'tests/Feature/ExportTest.php', 'changes' => 900]]),
    ]);
}

function ciRun(string $status = 'completed', ?string $conclusion = 'success'): array
{
    return ['id' => 7, 'path' => '.github/workflows/ci.yml', 'status' => $status, 'conclusion' => $conclusion];
}

it('names why a pull request needs the owner, and nothing for a small plain one', function () {
    expect(PullRequestRisk::reasons('acme/app', [['filename' => 'app/Export.php', 'changes' => 40], ['filename' => 'tests/Feature/ExportTest.php', 'changes' => 900]]))->toBe([])
        ->and(PullRequestRisk::reasons('acme/app', [
            ['filename' => 'database/migrations/2026_01_01_create_x.php', 'changes' => 10],
            ['filename' => 'app/Http/Middleware/Authenticate.php', 'changes' => 5],
            ['filename' => '.github/workflows/ci.yml', 'changes' => 1],
            ['filename' => 'composer.lock', 'changes' => 1],
            ['filename' => 'routes/web.php', 'changes' => 1],
            ['filename' => 'app/Big.php', 'changes' => 401],
        ]))->toBe(['migrations', 'sign_in', 'workflows', 'dependencies', 'config', 'size'])
        ->and(PullRequestRisk::reasons('acme/infra', [['filename' => 'roles/x.yml', 'changes' => 1]]))->toBe(['infra']);
});

it('posts a plain summary with the risk in the chat once, when the pull request opens', function () {
    [, , $issue] = agentProject();
    config()->set('services.anthropic.key', 'k');
    $issue->project->organization->forceFill(['ai_drafting_enabled' => true])->save();
    $issue->project->forceFill(['claude_enabled' => true])->save();
    $summarizer = new FakePullRequestSummarizer;
    app()->instance(PullRequestSummarizer::class, $summarizer);
    fakeReviewGitHub([]);
    $pullRequest = reviewPullRequest($issue);

    app(PreparePullRequestReviewAction::class)->handle($pullRequest);
    app(PreparePullRequestReviewAction::class)->handle($pullRequest->fresh());

    $message = $issue->chatMessages()->sole();
    expect($message->only(['role', 'body', 'pull_request_id']))->toBe(['role' => 'claude', 'body' => 'It adds an export button.', 'pull_request_id' => $pullRequest->id])
        ->and($pullRequest->fresh()->risk)->toBe([])
        ->and($summarizer->calls)->toHaveCount(1)
        ->and($summarizer->calls[0]['pullRequest'])->toContain('Needs the owner\'s OK: the button is grey.');
});

it('still posts the pull request without a summary when Claude fails or is off', function () {
    [, , $issue] = agentProject();
    app()->instance(PullRequestSummarizer::class, new FakePullRequestSummarizer(new PullRequestSummaryFailed('api_error')));
    fakeReviewGitHub([]);

    app(PreparePullRequestReviewAction::class)->handle(reviewPullRequest($issue));

    expect($issue->chatMessages()->sole()->body)->toBe('Pull request #12 is ready for your review.');
});

it('keeps the commit and text of a pull request and prepares its review when it opens, and starts over on a new commit', function () {
    Queue::fake();
    [, , $issue] = agentProject();
    $payload = fn (string $action, string $sha): array => [
        'action' => $action, 'repository' => ['full_name' => 'Ezomic/tracker'],
        'pull_request' => ['number' => 12, 'html_url' => 'https://github.com/Ezomic/tracker/pull/12', 'title' => 'T', 'state' => 'open', 'draft' => false, 'merged' => false, 'body' => 'Body', 'head' => ['ref' => "feature/{$issue->identifier}-export", 'sha' => $sha]],
    ];

    app(ApplyGithubPullRequestEventAction::class)->handle($payload('opened', 'abc'));
    $pullRequest = PullRequest::query()->sole();
    expect($pullRequest->only(['head_sha', 'body']))->toBe(['head_sha' => 'abc', 'body' => 'Body']);
    Queue::assertPushed(PreparePullRequestReviewJob::class, 1);

    $pullRequest->forceFill(['checks' => 'success', 'approved_at' => now(), 'screenshots_at' => now()])->save();
    app(ApplyGithubPullRequestEventAction::class)->handle($payload('synchronize', 'def'));

    expect($pullRequest->fresh()->only(['head_sha', 'checks', 'approved_at', 'screenshots_at']))->toBe(['head_sha' => 'def', 'checks' => null, 'approved_at' => null, 'screenshots_at' => null]);
    Queue::assertPushed(PreparePullRequestReviewJob::class, 1);
});

it('follows the pull request when another workflow ends on its commit, but not the agent workflow', function () {
    Queue::fake();
    config(['services.github.webhook_secret' => 'test-secret']);
    [, , $issue] = agentProject();
    reviewPullRequest($issue);
    $send = function (string $path): void {
        $data = ['action' => 'completed', 'repository' => ['full_name' => 'Ezomic/tracker'], 'workflow_run' => ['id' => 7, 'head_sha' => 'abc', 'path' => $path, 'conclusion' => 'success', 'html_url' => 'u']];
        test()->postJson('/api/webhooks/github', $data, [
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', (string) json_encode($data), 'test-secret'),
            'X-GitHub-Event' => 'workflow_run',
        ])->assertNoContent();
    };

    $send('.github/workflows/ci.yml');
    $send('.github/workflows/claude-ticket.yml');

    Queue::assertPushed(WatchPullRequestJob::class, 1);
});

it('keeps the checks pending while a workflow runs, and merges nothing unapproved', function () {
    [, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue, ['risk' => []]);
    fakeReviewGitHub([ciRun('in_progress', null)]);

    app(WatchPullRequestAction::class)->handle($pullRequest);

    expect($pullRequest->fresh()->checks)->toBe('pending');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/merge'));
});

it('merges an approved pull request once its checks pass, at the checked commit', function () {
    [$user, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue, ['risk' => ['migrations']]);
    fakeReviewGitHub([ciRun()]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/pull-requests/{$pullRequest->id}/approve")->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/12/merge') && $request['sha'] === 'abc' && $request['merge_method'] === 'merge');
    expect($pullRequest->fresh()->approved_by)->toBe($user->id)
        ->and($issue->chatMessages()->pluck('body')->all())->toBe(['Approved pull request #12.', 'Merged pull request #12: its checks passed.']);
});

it('says so once, and merges nothing, when the checks of an approved pull request fail', function () {
    [$user, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue, ['approved_by' => null]);
    $pullRequest->forceFill(['approved_by' => $user->id, 'approved_at' => now()])->save();
    fakeReviewGitHub([ciRun('completed', 'failure')]);

    app(WatchPullRequestAction::class)->handle($pullRequest);
    app(WatchPullRequestAction::class)->handle($pullRequest->fresh());

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/merge'));
    expect($issue->chatMessages()->where('body', 'like', '%failed%')->count())->toBe(1);
});

it('reports a merge GitHub refuses once, instead of trying every few minutes', function () {
    [$user, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue);
    $pullRequest->forceFill(['approved_by' => $user->id, 'approved_at' => now()])->save();
    fakeReviewGitHub([ciRun()], mergeStatus: 409);

    app(WatchPullRequestAction::class)->handle($pullRequest);
    app(WatchPullRequestAction::class)->handle($pullRequest->fresh());

    expect($pullRequest->fresh()->merge_error)->toBe('Base branch was modified.')
        ->and($issue->chatMessages()->sole()->body)->toBe('Pull request #12 could not be merged: Base branch was modified.');
    Http::assertSentCount(4);
});

it('merges a small plain pull request by itself only when the project allows it', function () {
    [, $project, $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue, ['risk' => []]);
    fakeReviewGitHub([ciRun()]);

    app(WatchPullRequestAction::class)->handle($pullRequest);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/merge'));

    $project->forceFill(['auto_merge_low_risk' => true])->save();
    $risky = reviewPullRequest($issue, ['number' => 13, 'risk' => ['size']]);
    app(WatchPullRequestAction::class)->handle($risky);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/merge'));

    app(WatchPullRequestAction::class)->handle($pullRequest->fresh());
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/12/merge'));
    expect($issue->chatMessages()->latest('id')->first()->body)->toBe('Merged pull request #12 by itself: it is small and plain, and its checks passed.');
});

it('posts the screenshots that differ from main once ci is done, as attachments', function () {
    Storage::fake(Attachment::DISK);
    [, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue);
    fakeReviewGitHub(
        [ciRun()],
        prScreenshots: screenshotZip(['Screenshots/export.png' => 'new', 'Screenshots/home.png' => 'same', 'Screenshots/notes.txt' => 'x']),
        mainScreenshots: screenshotZip(['Screenshots/export.png' => 'old', 'Screenshots/home.png' => 'same']),
    );

    app(WatchPullRequestAction::class)->handle($pullRequest);
    app(WatchPullRequestAction::class)->handle($pullRequest->fresh());

    $attachment = $issue->attachments()->sole();
    expect($attachment->only(['name', 'mime_type', 'size']))->toBe(['name' => 'screenshot-12-export.png', 'mime_type' => 'image/png', 'size' => 3])
        ->and(Storage::disk(Attachment::DISK)->get($attachment->path))->toBe('new')
        ->and($issue->chatMessages()->sole()->body)->toBe("Screenshots of the pages pull request #12 changes (1 of 1):\n\n![export.png](/issues/{$issue->identifier}/attachments/{$attachment->id})");
});

it('shows the pull request on its first message, and lets only editors approve it', function () {
    [$user, , $issue] = agentProject();
    $pullRequest = reviewPullRequest($issue, ['risk' => ['migrations'], 'checks' => 'success']);
    $issue->chatMessages()->create(['role' => 'claude', 'body' => 'Summary.', 'pull_request_id' => $pullRequest->id]);
    $reader = member($issue->project, ProjectLevel::Read);

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('chat.0.pullRequest', ['id' => $pullRequest->id, 'number' => 12, 'url' => 'https://github.com/Ezomic/tracker/pull/12', 'repository' => 'ezomic/tracker', 'state' => 'open', 'checks' => 'success', 'risk' => ['migrations'], 'approvedBy' => null]));

    $this->actingAs($reader)->post("/issues/{$issue->identifier}/pull-requests/{$pullRequest->id}/approve")->assertForbidden();
    $other = Issue::factory()->create(['project_id' => $issue->project_id]);
    $this->actingAs($user)->post("/issues/{$other->identifier}/pull-requests/{$pullRequest->id}/approve")->assertNotFound();

    $pullRequest->forceFill(['state' => PullRequestState::Merged])->save();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/pull-requests/{$pullRequest->id}/approve")->assertSessionHasErrors('chat');
});

it('follows only the open pull requests of projects with the agent', function () {
    [, , $issue] = agentProject();
    reviewPullRequest($issue);
    reviewPullRequest($issue, ['number' => 13, 'state' => PullRequestState::Merged]);
    fakeReviewGitHub([ciRun('in_progress', null)]);

    $this->artisan('pull-requests:watch')->assertSuccessful();

    expect(PullRequest::query()->where('number', 12)->value('checks'))->toBe('pending')
        ->and(PullRequest::query()->where('number', 13)->value('checks'))->toBeNull();
});
