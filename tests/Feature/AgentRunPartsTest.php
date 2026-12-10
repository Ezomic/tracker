<?php

declare(strict_types=1);

use App\Actions\StartAgentRunAction;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['services.github.webhook_secret' => 'test-secret']);
});

/**
 * A ticket Claude was started on in run 7 of Acme/admin, on $branch.
 *
 * @return array{0: User, 1: Issue}
 */
function partTicket(?string $part = ''): array
{
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user, ['key' => 'PART', 'github_repos' => ['https://github.com/Acme/admin']]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::InReview]);
    $issue->forceFill(['branch_name' => "feature/{$issue->identifier}-export"])->saveQuietly();
    $branch = $part === null ? null : "feature/{$issue->identifier}-export{$part}";
    $issue->recordActivity('agent_started', array_filter([
        'url' => 'https://github.com/Acme/admin/actions/runs/7',
        'run_id' => 7,
        'repository' => 'acme/admin',
        'moved' => true,
        'branch' => $branch,
    ]), $user->id);

    return [$user, $issue];
}

function partHandover(?string $text): string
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

function fakePartRun(?string $prText, int $dispatchStatus = 200): void
{
    Http::fake([
        'api.github.com/repos/Acme/admin/actions/runs/7/artifacts*' => Http::response(['artifacts' => [[
            'size_in_bytes' => 1000,
            'archive_download_url' => 'https://api.github.com/repos/Acme/admin/actions/artifacts/99/zip',
        ]]]),
        'api.github.com/repos/Acme/admin/actions/artifacts/99/zip' => Http::response(partHandover($prText)),
        'api.github.com/repos/Acme/admin/actions/workflows/claude-ticket.yml/dispatches' => Http::response(
            $dispatchStatus === 200 ? ['workflow_run_id' => 8, 'html_url' => 'https://github.com/Acme/admin/actions/runs/8'] : [],
            $dispatchStatus,
        ),
        'api.github.com/repos/Acme/admin' => Http::response(['default_branch' => 'main']),
    ]);
}

function partRunEnded(string $conclusion = 'success'): TestResponse
{
    $body = (string) json_encode([
        'action' => 'completed',
        'workflow_run' => [
            'id' => 7,
            'path' => '.github/workflows/claude-ticket.yml',
            'conclusion' => $conclusion,
            'html_url' => 'https://github.com/Acme/admin/actions/runs/7',
        ],
        'repository' => ['full_name' => 'Acme/admin'],
    ]);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'workflow_run',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

function mergePart(Issue $issue, string $prBody, string $part = ''): TestResponse
{
    $branch = "feature/{$issue->identifier}-export{$part}";
    $body = (string) json_encode([
        'action' => 'closed',
        'repository' => ['full_name' => 'Acme/admin'],
        'pull_request' => [
            'number' => 4,
            'head' => ['ref' => $branch],
            'html_url' => 'https://github.com/Acme/admin/pull/4',
            'merged' => true,
            'body' => $prBody,
        ],
    ]);

    return test()->call('POST', '/api/webhooks/github', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-secret'),
    ], $body);
}

/** @return list<array<string, mixed>> */
function dispatchedParts(): array
{
    return Http::recorded()
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/dispatches'))
        ->map(fn (array $pair) => $pair[0]['inputs'])
        ->values()->all();
}

it('starts the next part on its own branch, on top of the part just built, once the run ends', function () {
    [$user, $issue] = partTicket();
    fakePartRun("Company list (part 1 of 5)\n\n## Not in this PR\n\nPart 1 of 5.\n\n- Part 2 of 5: profile");

    partRunEnded()->assertNoContent();

    $inputs = dispatchedParts();
    $started = $issue->activities()->where('type', 'agent_started')->orderByDesc('id')->first();
    expect($inputs)->toHaveCount(1)
        ->and($inputs[0]['branch'])->toBe("feature/{$issue->identifier}-export-part2")
        ->and($inputs[0]['base'])->toBe("feature/{$issue->identifier}-export")
        ->and($started->user_id)->toBe($user->id)
        ->and($started->data)->toMatchArray(['run_id' => 8, 'repository' => 'acme/admin', 'branch' => "feature/{$issue->identifier}-export-part2"])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InReview);
});

it('names each later part after the ticket branch, not after the part before', function () {
    [, $issue] = partTicket('-part2');
    fakePartRun("Profile\n\n## Not in this PR\n\nPart 2 of 5.");

    partRunEnded();

    expect(dispatchedParts()[0])->toMatchArray(['branch' => "feature/{$issue->identifier}-export-part3", 'base' => "feature/{$issue->identifier}-export-part2"]);
});

it('stops after the last part, and for work that was not split', function (?string $text) {
    partTicket();
    fakePartRun($text);

    partRunEnded();

    expect(dispatchedParts())->toBe([]);
})->with([
    'last part' => ["Link customers\n\n## Not in this PR\n\nPart 5 of 5."],
    'not split' => ["Export\n\nAll of it."],
    'no part line' => ["Export\n\n## Not in this PR\n\nNothing."],
    'a part past the end' => ["Odd\n\n## Not in this PR\n\nPart 6 of 5."],
    'too many parts' => ["Huge\n\n## Not in this PR\n\nPart 1 of 21."],
]);

it('starts no next part after a failed run, or for a run without a known branch', function (string $conclusion, ?string $branch) {
    partTicket($branch);
    fakePartRun("List\n\n## Not in this PR\n\nPart 1 of 5.");

    partRunEnded($conclusion);

    expect(dispatchedParts())->toBe([]);
})->with([
    'failed' => ['failure', ''],
    'started before branches were kept' => ['success', null],
]);

it('notes on the ticket when the next part cannot start, and leaves its status', function () {
    [, $issue] = partTicket();
    fakePartRun("List\n\n## Not in this PR\n\nPart 1 of 5.", 404);

    partRunEnded();

    expect($issue->activities()->where('type', 'agent_next_failed')->sole()->data)
        ->toMatchArray(['repository' => 'acme/admin', 'part' => 2])
        ->and($issue->refresh()->status)->toBe(IssueStatus::InReview);
});

it('keeps the ticket open when a part that is not the last is merged', function () {
    [, $issue] = partTicket();
    Http::fake();

    mergePart($issue, "Company list\n\n## Not in this PR\n\nPart 1 of 5.")->assertNoContent();

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview)
        ->and($issue->activities()->where('type', 'pr_merged')->count())->toBe(1);
    Http::assertNothingSent();
});

it('closes the ticket when its last part is merged', function () {
    [, $issue] = partTicket('-part5');
    $issue->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 7, 'conclusion' => 'success']);

    mergePart($issue, "Link customers\n\n## Not in this PR\n\nPart 5 of 5.", '-part5');

    expect($issue->refresh()->status)->toBe(IssueStatus::Done);
});

it('keeps the branch of every run it starts', function () {
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user, ['key' => 'KEEP', 'github_repos' => ['https://github.com/Acme/admin']]);
    $issue = Issue::factory()->create(['project_id' => $project->id]);
    Http::fake([
        'api.github.com/repos/Acme/admin/actions/workflows/claude-ticket.yml/dispatches' => Http::response(['workflow_run_id' => 3, 'html_url' => 'https://github.com/r']),
        'api.github.com/repos/Acme/admin' => Http::response(['default_branch' => 'main']),
    ]);

    app(StartAgentRunAction::class)->handle($issue, $user, 'Acme/admin');

    expect($issue->activities()->where('type', 'agent_started')->sole()->data['branch'])->toBe($issue->branch_name)
        ->and(dispatchedParts()[0])->not->toHaveKey('base');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches'));
});

it('starts each part once, also when a part is built again', function () {
    [$user, $issue] = partTicket();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 5, 'repository' => 'acme/admin', 'branch' => "feature/{$issue->identifier}-export-part2"], $user->id);
    fakePartRun("List\n\n## Not in this PR\n\nPart 1 of 5.");

    partRunEnded();

    expect(dispatchedParts())->toBe([]);
});

it('starts nothing when the text names another part than the branch is for', function (string $part, string $text) {
    partTicket($part);
    fakePartRun("Odd\n\n## Not in this PR\n\n{$text}");

    partRunEnded();

    expect(dispatchedParts())->toBe([]);
})->with([
    'an earlier part' => ['-part3', 'Part 1 of 5.'],
    'a later part' => ['', 'Part 2 of 5.'],
    'a branch of another kind' => ['-fix', 'Part 1 of 5.'],
]);

it('stops the series when the ticket was put back, closed or is done', function (IssueStatus $status) {
    [, $issue] = partTicket();
    $issue->forceFill(['status' => $status])->saveQuietly();
    fakePartRun("List\n\n## Not in this PR\n\nPart 1 of 5.");

    partRunEnded();

    expect(dispatchedParts())->toBe([])
        ->and($issue->refresh()->status)->toBe($status);
})->with([IssueStatus::Backlog, IssueStatus::Done]);

it('notes on the ticket when it cannot read which part a run built', function () {
    [, $issue] = partTicket();
    Http::fake(['api.github.com/*' => Http::response(['artifacts' => []])]);

    partRunEnded();

    expect($issue->activities()->where('type', 'agent_next_failed')->sole()->data)
        ->toBe(['repository' => 'acme/admin', 'reason' => 'no-handover']);
});

it('keeps the ticket open when a part in bold that is not the last is merged', function () {
    [, $issue] = partTicket();
    Http::fake();

    mergePart($issue, "List\n\n## Not in this PR\n\n**Part 1 of 5**");

    expect($issue->refresh()->status)->toBe(IssueStatus::InReview);
});
