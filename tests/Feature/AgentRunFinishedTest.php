<?php

declare(strict_types=1);

use App\Actions\FinishAgentRunAction;
use App\Actions\StartAgentRunAction;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Models\Issue;
use App\Models\User;
use App\Support\TicketText;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

/**
 * A ticket Claude was started on in run 7 of Ezomic/tracker, as the start records it.
 *
 * @return array{0: User, 1: Issue}
 */
function startedTicket(bool $moved = true, int $runId = 7): array
{
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user, ['github_repos' => ['https://github.com/Ezomic/tracker']]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::InProgress]);
    $issue->recordActivity('agent_started', [
        'url' => "https://github.com/Ezomic/tracker/actions/runs/{$runId}",
        'run_id' => $runId,
        'repository' => 'ezomic/tracker',
        'moved' => $moved,
    ], $user->id);

    return [$user, $issue];
}

function handoverZip(?string $text): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('work.bundle', 'bundle');

    if ($text !== null) {
        $zip->addFromString('pr.md', $text);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

function fakeHandover(?string $text, int $runId = 7): void
{
    Http::fake([
        "api.github.com/repos/Ezomic/tracker/actions/runs/{$runId}/artifacts*" => Http::response(['artifacts' => [[
            'size_in_bytes' => 1000,
            'archive_download_url' => 'https://api.github.com/repos/Ezomic/tracker/actions/artifacts/99/zip',
        ]]]),
        'api.github.com/repos/Ezomic/tracker/actions/artifacts/99/zip' => Http::response(handoverZip($text)),
    ]);
}

function sendWorkflowRun(array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => 'completed',
        'workflow_run' => [
            'id' => 7,
            'path' => '.github/workflows/claude-ticket.yml',
            'conclusion' => 'failure',
            'html_url' => 'https://github.com/Ezomic/tracker/actions/runs/7',
        ],
        'repository' => ['full_name' => 'Ezomic/tracker'],
    ], $overrides);
    $body = (string) json_encode($payload);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'workflow_run',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

it('puts the questions of a run without a pull request on the ticket and moves it back to the backlog', function () {
    [, $issue] = startedTicket();
    fakeHandover("AB#5 Questions before building\n\n1. **Which app?** The admin app or this one?");

    sendWorkflowRun()->assertNoContent();

    $comment = $issue->comments()->sole();
    expect($issue->refresh()->status)->toBe(IssueStatus::Backlog)
        ->and($comment->user_id)->toBeNull()
        ->and($comment->author_name)->toBe('Claude')
        ->and($comment->body)->toContain('https://github.com/Ezomic/tracker/actions/runs/7')
        ->and($comment->body)->toContain('**Which app?** The admin app or this one?')
        ->and($issue->activities()->where('type', 'agent_finished')->sole()->data)
        ->toBe(['url' => 'https://github.com/Ezomic/tracker/actions/runs/7', 'run_id' => 7, 'conclusion' => 'failure'])
        ->and(TicketText::for($issue))->toContain('**Claude**');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/actions/runs/7/artifacts') && $request['name'] === 'handover');
});

it('says so when the run left no notes', function (?string $text) {
    [, $issue] = startedTicket();
    fakeHandover($text);

    sendWorkflowRun(['workflow_run' => ['conclusion' => 'cancelled']]);

    expect($issue->comments()->sole()->body)->toContain('left no notes')
        ->and($issue->refresh()->status)->toBe(IssueStatus::Backlog);
})->with(['no pr.md' => [null], 'an empty pr.md' => ["  \n"]]);

it('says so when GitHub has no handover for the run', function () {
    [, $issue] = startedTicket();
    Http::fake(['api.github.com/*' => Http::response(['artifacts' => []])]);

    sendWorkflowRun();

    expect($issue->comments()->sole()->body)->toContain('left no notes');
});

it('leaves a ticket the run did not take out of the backlog where it is', function () {
    [, $issue] = startedTicket(moved: false);
    fakeHandover('Questions');

    sendWorkflowRun();

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->comments()->count())->toBe(1);
});

it('only notes a successful run, whose pull request moves the ticket', function () {
    [, $issue] = startedTicket();
    Http::fake();

    sendWorkflowRun(['workflow_run' => ['conclusion' => 'success']]);

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->comments()->count())->toBe(0)
        ->and($issue->activities()->where('type', 'agent_finished')->sole()->data['conclusion'])->toBe('success');
    Http::assertNothingSent();
});

it('leaves a ticket that moved on in the meantime alone', function () {
    [, $issue] = startedTicket();
    $issue->forceFill(['status' => IssueStatus::InReview])->save();
    Http::fake();

    sendWorkflowRun();

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview)
        ->and($issue->comments()->count())->toBe(0);
});

it('leaves the ticket to a newer run when an older one ends', function () {
    [$user, $issue] = startedTicket();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 8, 'repository' => 'ezomic/tracker', 'moved' => false], $user->id);
    Http::fake();

    sendWorkflowRun();

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->comments()->count())->toBe(0)
        ->and($issue->activities()->where('type', 'agent_finished')->count())->toBe(1);
});

it('handles a run once when GitHub delivers it again', function () {
    [, $issue] = startedTicket();
    fakeHandover('Questions');

    sendWorkflowRun();
    $issue->forceFill(['status' => IssueStatus::InProgress])->save();
    sendWorkflowRun();

    expect($issue->comments()->count())->toBe(1)
        ->and($issue->activities()->where('type', 'agent_finished')->count())->toBe(1);
});

it('lets Claude be started again right after the run ends', function () {
    [, $issue] = startedTicket();
    Cache::put("agent-run:{$issue->id}", true, StartAgentRunAction::LOCK_SECONDS);
    fakeHandover('Questions');

    sendWorkflowRun();

    expect(Cache::has("agent-run:{$issue->id}"))->toBeFalse();
});

it('ignores runs it did not start, other workflows and unfinished runs', function (array $overrides) {
    [, $issue] = startedTicket();
    Http::fake();

    sendWorkflowRun($overrides)->assertNoContent();

    expect($issue->refresh()->status)->toBe(IssueStatus::InProgress)
        ->and($issue->activities()->where('type', 'agent_finished')->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([
    'another run' => [['workflow_run' => ['id' => 9]]],
    'the same run id in another repository' => [['repository' => ['full_name' => 'Ezomic/infra']]],
    'another workflow' => [['workflow_run' => ['path' => '.github/workflows/tests.yml']]],
    'a run still going' => [['action' => 'in_progress']],
    'no run id' => [['workflow_run' => ['id' => 'seven']]],
]);

it('keeps only the start of an overlong handover, without a broken character', function () {
    [, $issue] = startedTicket();
    fakeHandover(str_repeat('a', FinishAgentRunAction::TEXT_MAX - 1).'é and more');

    sendWorkflowRun();

    $body = $issue->comments()->sole()->body;
    expect($body)->not->toContain('and more')
        ->and(mb_check_encoding($body, 'UTF-8'))->toBeTrue()
        ->and($body)->toEndWith(str_repeat('a', 10).'?');
});

it('shows Claude as the author of its comment', function () {
    [$user, $issue] = startedTicket();
    fakeHandover('Questions');
    sendWorkflowRun();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page->where('timeline', fn ($timeline) => collect($timeline)
            ->contains(fn (array $item) => $item['kind'] === 'comment' && $item['authorName'] === 'Claude' && $item['user'] === null)));
});
