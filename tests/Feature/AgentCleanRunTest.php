<?php

declare(strict_types=1);

use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\User;
use App\Support\AgentBranch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/**
 * A ticket a run already worked on: the agent's notes, the context an earlier
 * run was given, and an ordinary comment from the owner.
 *
 * @return array{0: User, 1: Issue}
 */
function ticketWithEarlierRun(?string $pullRequest = 'https://github.com/Ezomic/tracker/pull/12'): array
{
    [$user, , $issue] = agentProject();
    $issue->forceFill(['github_pr_url' => $pullRequest])->saveQuietly();
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/Ezomic/tracker/actions/runs/1'], $user->id);
    $issue->comments()->create(['user_id' => null, 'author_name' => 'Claude', 'body' => 'Claude stopped without opening a pull request. Old notes.', 'from_agent_run' => true]);
    $issue->comments()->create(['user_id' => $user->id, 'body' => "**Context given to Claude's run:**\n\nLoad it from a migration.", 'from_agent_run' => true]);
    $issue->comments()->create(['user_id' => $user->id, 'body' => 'The owner decided: use a CSV.']);

    return [$user, $issue];
}

function fakeGitHubForCleanRun(int $closeStatus = 200): void
{
    Http::fake([
        'api.github.com/repos/Ezomic/tracker/actions/workflows/claude-ticket.yml/dispatches' => Http::response(['workflow_run_id' => 8, 'html_url' => 'https://github.com/Ezomic/tracker/actions/runs/8']),
        'api.github.com/repos/Ezomic/tracker/issues/12/comments' => Http::response([], $closeStatus === 200 ? 201 : $closeStatus),
        'api.github.com/repos/Ezomic/tracker/pulls/12' => Http::response([], $closeStatus),
        'api.github.com/repos/Ezomic/tracker' => Http::response(['default_branch' => 'main']),
    ]);
}

it('numbers the rounds of a clean run on the branch', function (string $branch, string $next) {
    expect(AgentBranch::next($branch))->toBe($next);
})->with([
    'first clean run' => ['feature/AGT-1-export-to-pdf', 'feature/AGT-1-export-to-pdf-r2'],
    'next round' => ['feature/AGT-1-export-to-pdf-r2', 'feature/AGT-1-export-to-pdf-r3'],
    'past nine' => ['feature/AGT-1-export-to-pdf-r9', 'feature/AGT-1-export-to-pdf-r10'],
    'a slug ending in a number' => ['feature/AGT-1-step-2', 'feature/AGT-1-step-2-r2'],
]);

it('builds on earlier runs by default: same branch, with their notes and context', function () {
    [$user, $issue] = ticketWithEarlierRun();
    $branch = $issue->branch_name;
    fakeGitHubForCleanRun();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent")->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request['inputs']['branch'] === $branch
        && str_contains($request['inputs']['ticket'], 'Old notes.')
        && str_contains($request['inputs']['ticket'], 'Load it from a migration.'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/pulls/'));
    expect($issue->refresh()->branch_name)->toBe($branch)
        ->and($issue->github_pr_url)->toBe('https://github.com/Ezomic/tracker/pull/12');
});

it('starts clean on a new branch without what earlier runs left, and closes the earlier pull request', function () {
    [$user, $issue] = ticketWithEarlierRun();
    $branch = $issue->branch_name;
    fakeGitHubForCleanRun();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => true, 'context' => 'Use the deploy.'])
        ->assertRedirect()->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Claude is starting clean on a new branch.']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request['inputs']['branch'] === "{$branch}-r2"
        && str_contains($request['inputs']['ticket'], 'The owner decided: use a CSV.')
        && ! str_contains($request['inputs']['ticket'], 'Old notes.')
        && ! str_contains($request['inputs']['ticket'], 'Load it from a migration.')
        && str_ends_with($request['inputs']['ticket'], 'Use the deploy.'));
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/issues/12/comments')
        && $request['body'] === "Replaced by a clean run of Claude on `{$branch}-r2`, started from the tracker.");
    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/pulls/12')
        && $request['state'] === 'closed');

    $issue->refresh();
    expect($issue->branch_name)->toBe("{$branch}-r2")
        ->and($issue->github_pr_url)->toBeNull()
        ->and($issue->activities()->where('type', 'agent_started')->latest('id')->first()->data)->toMatchArray([
            'clean' => true,
            'replaced' => 'https://github.com/Ezomic/tracker/pull/12',
        ])
        ->and($issue->comments()->where('body', "**Context given to Claude's run:**\n\nUse the deploy.")->sole()->from_agent_run)->toBeTrue();
});

it('asks to close the earlier pull request by hand when GitHub refuses', function () {
    [$user, $issue] = ticketWithEarlierRun();
    fakeGitHubForCleanRun(closeStatus: 403);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => true])
        ->assertRedirect()->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Claude is starting clean on a new branch. Close the earlier pull request by hand: https://github.com/Ezomic/tracker/pull/12']);

    expect($issue->refresh()->branch_name)->toEndWith('-r2');
});

it('starts clean without a pull request to close', function () {
    [$user, $issue] = ticketWithEarlierRun(pullRequest: null);
    fakeGitHubForCleanRun();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => true])
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Claude is starting clean on a new branch.']);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/pulls/') || str_contains($request->url(), '/issues/'));
});

it('keeps the branch and the pull request when the clean run does not start', function () {
    [$user, $issue] = ticketWithEarlierRun();
    $branch = $issue->branch_name;
    Http::fake([
        'api.github.com/repos/Ezomic/tracker/actions/workflows/claude-ticket.yml/dispatches' => Http::response([], 500),
        'api.github.com/repos/Ezomic/tracker' => Http::response(['default_branch' => 'main']),
    ]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => true])->assertSessionHasErrors('agent');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/pulls/'));
    expect($issue->refresh()->branch_name)->toBe($branch)
        ->and($issue->github_pr_url)->toBe('https://github.com/Ezomic/tracker/pull/12');
});

it('names a clean run of an Azure ticket after its work item, in the next round', function () {
    [$user, $issue] = ticketWithEarlierRun(pullRequest: null);
    $issue->forceFill(['source' => AzureSync::SOURCE, 'external_ref' => '15', 'branch_name' => "feature/{$issue->identifier}-export-to-pdf"])->saveQuietly();
    fakeGitHubForCleanRun();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => true])->assertRedirect();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/dispatches')
        && $request['inputs']['branch'] === 'feature/AB15-export-to-pdf-r2');
});

it('refuses a clean flag that is not a yes or no', function () {
    [$user, $issue] = ticketWithEarlierRun();
    fakeGitHubForCleanRun();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/agent", ['clean' => 'maybe'])->assertSessionHasErrors('clean');
});

it('marks the agent notes of a run that stopped as left by a run', function () {
    [$user, $issue] = ticketWithEarlierRun();

    expect($issue->comments()->where('from_agent_run', true)->count())->toBe(2)
        ->and($issue->comments()->where('from_agent_run', false)->sole()->body)->toBe('The owner decided: use a CSV.');
});

it('tells the dialog whether a run worked on the ticket before', function () {
    [$user, $worked] = ticketWithEarlierRun();
    $fresh = Issue::factory()->create(['project_id' => $worked->project_id]);

    $this->actingAs($user)->get("/issues/{$fresh->identifier}")->assertInertia(fn (AssertableInertia $page) => $page->where('agentEarlierRuns', false));
    $this->actingAs($user)->get("/issues/{$worked->identifier}")->assertInertia(fn (AssertableInertia $page) => $page->where('agentEarlierRuns', true));
});

it('marks the run comments that were there before, in English and Dutch, and nothing else', function () {
    [$user, , $issue] = agentProject();
    $make = fn (array $attributes) => $issue->comments()->create($attributes);
    $notes = $make(['user_id' => null, 'author_name' => 'Claude', 'body' => 'Claude stopped without opening a pull request. Its notes, from the run:']);
    $dutchNotes = $make(['user_id' => null, 'author_name' => 'Claude', 'body' => 'Claude is gestopt zonder pull request en liet geen notities achter.']);
    $context = $make(['user_id' => $user->id, 'body' => "**Context given to Claude's run:**\n\nUse fake data."]);
    $dutchContext = $make(['user_id' => $user->id, 'body' => "**Context meegegeven aan de run van Claude:**\n\nGebruik nepdata."]);
    $quoted = $make(['user_id' => $user->id, 'body' => 'Claude stopped without opening a pull request, so I fixed it.']);
    $owner = $make(['user_id' => $user->id, 'body' => 'The owner decided: use a CSV.']);
    $migration = require database_path('migrations/2026_12_15_000001_add_from_agent_run_to_comments.php');
    $migration->down();

    $migration->up();

    expect(DB::table('comments')->where('from_agent_run', true)->orderBy('id')->pluck('id')->all())
        ->toBe([$notes->id, $dutchNotes->id, $context->id, $dutchContext->id])
        ->and($quoted->refresh()->from_agent_run)->toBeFalse()
        ->and($owner->refresh()->from_agent_run)->toBeFalse();
});
