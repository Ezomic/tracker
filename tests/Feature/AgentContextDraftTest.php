<?php

declare(strict_types=1);

use App\Enums\ProjectLevel;
use App\Models\ClaudeUsage;
use App\Models\Issue;
use App\Models\User;
use App\Services\AgentContext\AgentContextDrafter;
use App\Services\AgentContext\AgentContextDraftFailed;
use App\Services\AgentContext\ClaudeAgentContextDrafter;
use App\Support\ClaudeUsageTag;
use App\Support\ReadinessCriteria;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeAgentContextDrafter;

/**
 * agentProject() with Claude drafting switched on as well.
 *
 * @return array{0: User, 1: Issue}
 */
function draftableAgentTicket(): array
{
    [$user, $project, $issue] = agentProject();
    config()->set('services.anthropic.key', 'test-key');
    $project->organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project->forceFill(['claude_enabled' => true])->save();

    return [$user, $issue];
}

/**
 * @param  array<string, string>  $criteria
 */
function fakeContextDrafter(string|AgentContextDraftFailed $result, array $criteria = []): FakeAgentContextDrafter
{
    $drafter = new FakeAgentContextDrafter($result, $criteria);
    app()->instance(AgentContextDrafter::class, $drafter);

    return $drafter;
}

it('drafts context for the run from the ticket, its open questions and the repository', function () {
    [$user, $issue] = draftableAgentTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'can_start' => true, 'score' => 80, 'summary' => 'Almost.', 'missing' => ['The export list'],
        'questions' => ['Who may export?'], 'suggestions' => ['Admins only.'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $drafter = fakeContextDrafter("- Use fake data for the list.\n- Admins only.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")
        ->assertOk()
        ->assertJsonPath('context', "- Use fake data for the list.\n- Admins only.");

    expect($drafter->tickets[0])->toContain('Export to PDF')
        ->toContain("## What an earlier check found missing\n\n- Missing: The export list\n- Question: Who may export? Suggested: Admins only.")
        ->toContain('This run works in Ezomic/tracker.')
        ->and($issue->refresh()->comments()->count())->toBe(0);
});

it('lists a question without a suggested answer on its own', function () {
    [$user, $issue] = draftableAgentTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => [], 'questions' => ['Which paper size?'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $drafter = fakeContextDrafter('- A4.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk();

    expect($drafter->tickets[0])->toContain("## What an earlier check found missing\n\n- Question: Which paper size?\n\n## This run");
});

it('keeps the drafts of two tickets apart, even when they read the same', function () {
    [$user, $issue] = draftableAgentTicket();
    $twin = Issue::factory()->create(['project_id' => $issue->project_id, 'title' => $issue->title, 'description' => $issue->description, 'status' => $issue->status]);
    $drafter = fakeContextDrafter('- Draft.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk();
    $this->actingAs($user)->postJson("/issues/{$twin->identifier}/agent/context")->assertOk();

    expect($drafter->tickets)->toHaveCount(2);
});

it('asks Claude once per version of the ticket', function () {
    [$user, $issue] = draftableAgentTicket();
    $drafter = fakeContextDrafter('- Use fake data.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk()->assertJsonPath('context', '- Use fake data.');
    expect($drafter->tickets)->toHaveCount(1);

    $issue->update(['description' => 'Now with a list of columns.']);
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk();
    expect($drafter->tickets)->toHaveCount(2);
});

it('asks Claude again for another repository, after a new check, or after the epic changes', function () {
    [$user, $issue] = draftableAgentTicket();
    $issue->project->forceFill(['github_repos' => ['https://github.com/Ezomic/tracker', 'https://github.com/Ezomic/site']])->save();
    $epic = Issue::factory()->create(['project_id' => $issue->project_id, 'title' => 'Exports', 'description' => 'All exports.']);
    $issue->forceFill(['parent_id' => $epic->id])->saveQuietly();
    $drafter = fakeContextDrafter('- Draft.');
    $ask = fn (array $body = []) => $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context", $body)->assertOk();

    $ask();
    $ask(['repository' => 'Ezomic/site']);
    $ask(['repository' => 'Ezomic/site']);
    expect($drafter->tickets)->toHaveCount(2);

    $issue->forceFill(['readiness' => [
        'ready' => true, 'can_start' => true, 'score' => 90, 'summary' => 'Fine.', 'missing' => [], 'questions' => [], 'suggestions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->addMinute()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $ask();
    expect($drafter->tickets)->toHaveCount(3);

    $epic->update(['description' => 'All exports, as CSV only.']);
    $ask();
    expect($drafter->tickets)->toHaveCount(4)
        ->and($drafter->tickets[3])->toContain('as CSV only');
});

it('cuts a draft to what the start accepts', function () {
    [$user, $issue] = draftableAgentTicket();
    fakeContextDrafter(str_repeat('é', 6000));

    $context = $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk()->json('context');

    expect($context)->toBe(str_repeat('é', 5000));
});

it('drafts for a picked linked repository, and refuses one that is not linked', function () {
    [$user, $issue] = draftableAgentTicket();
    $issue->project->forceFill(['github_repos' => ['https://github.com/Ezomic/tracker', 'https://github.com/Ezomic/site']])->save();
    $drafter = fakeContextDrafter('- Site only.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context", ['repository' => 'Ezomic/site'])->assertOk();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context", ['repository' => 'Ezomic/other'])->assertUnprocessable();

    expect($drafter->tickets)->toHaveCount(1)
        ->and($drafter->tickets[0])->toContain('This run works in Ezomic/site.');
});

it('gives the readiness score now and as the draft would make it, never lower', function () {
    [$user, $issue] = draftableAgentTicket();
    $current = ['goal' => 'met', 'result' => 'met', 'acceptance' => 'partial', 'roles' => 'n/a', 'data' => 'partial', 'errors' => 'partial', 'consistency' => 'met', 'buildable' => 'missing'];
    $issue->forceFill(['readiness' => [
        'ready' => false, 'can_start' => false, 'score' => 64, 'criteria' => $current, 'summary' => 'Not yet.', 'missing' => ['The export'], 'questions' => [], 'suggestions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $drafter = fakeContextDrafter('- Aanname: gebruik nepdata.', [
        'goal' => 'partial', 'result' => 'met', 'acceptance' => 'n/a', 'roles' => 'met',
        'data' => 'met', 'errors' => 'met', 'consistency' => 'met', 'buildable' => 'partial',
    ]);

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")
        ->assertOk()
        ->assertExactJson(['context' => '- Aanname: gebruik nepdata.', 'score_before' => 64, 'score_after' => 86]);

    expect($drafter->tickets[0])->toContain("## Current checklist ratings\n\n- goal: met\n- result: met\n- acceptance: partial\n- roles: n/a\n- data: partial\n- errors: partial\n- consistency: met\n- buildable: missing");
});

it('gives no scores when the ticket has no rated check to compare with', function (?array $readiness) {
    [$user, $issue] = draftableAgentTicket();
    $issue->forceFill(['readiness' => $readiness])->saveQuietly();
    fakeContextDrafter('- Use fake data.', array_fill_keys(ReadinessCriteria::KEYS, 'met'));

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")
        ->assertOk()
        ->assertExactJson(['context' => '- Use fake data.', 'score_before' => null, 'score_after' => null]);
})->with([
    'never checked' => [null],
    'checked before the checklist' => [[
        'ready' => false, 'score' => 70, 'summary' => 'Old.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'x', 'checked_at' => '2026-11-01T10:00:00+00:00', 'checked_by' => null, 'posted' => false,
    ]],
]);

it('scores only the points the last check rated, so an older checklist never reads as a drop', function () {
    [$user, $issue] = draftableAgentTicket();
    $current = ['goal' => 'met', 'result' => 'met', 'acceptance' => 'met', 'roles' => 'met', 'data' => 'met', 'errors' => 'met', 'consistency' => 'met'];
    $issue->forceFill(['readiness' => [
        'ready' => true, 'score' => 100, 'criteria' => $current, 'summary' => 'Ready.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $drafter = fakeContextDrafter('', [...array_fill_keys(ReadinessCriteria::KEYS, 'met'), 'buildable' => 'partial']);

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")
        ->assertOk()
        ->assertExactJson(['context' => '', 'score_before' => 100, 'score_after' => 100]);

    expect($drafter->tickets[0])->toContain("- consistency: met\n\n## This run");
});

it('answers an empty draft when there is nothing to add', function () {
    [$user, $issue] = draftableAgentTicket();
    fakeContextDrafter('');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk()->assertJsonPath('context', '');
});

it('says so when Claude cannot draft, and does not keep the failure', function () {
    [$user, $issue] = draftableAgentTicket();
    fakeContextDrafter(new AgentContextDraftFailed('api_error'));

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")
        ->assertStatus(502)
        ->assertExactJson(['message' => __('AI could not draft context for this run. Write your own, or leave it empty.')]);

    $drafter = fakeContextDrafter('- Retry worked.');
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk()->assertJsonPath('context', '- Retry worked.');
    expect($drafter->tickets)->toHaveCount(1);
});

it('drafts only for project admins, with Claude and the agent both set up', function (Closure $break) {
    [$user, $issue] = draftableAgentTicket();
    $drafter = fakeContextDrafter('- Never.');
    $actor = $break($user, $issue) ?? $user;

    $this->actingAs($actor)->postJson("/issues/{$issue->identifier}/agent/context")->assertForbidden();

    expect($drafter->tickets)->toBe([]);
})->with([
    'a member who cannot manage the project' => fn (User $user, Issue $issue) => member($issue->project, ProjectLevel::Write),
    'Claude off for the project' => function (User $user, Issue $issue): null {
        $issue->project->forceFill(['claude_enabled' => false])->save();

        return null;
    },
    'Claude drafting off' => function (User $user, Issue $issue): null {
        $issue->project->organization->forceFill(['ai_drafting_enabled' => false])->save();

        return null;
    },
    'no agent token' => function (): null {
        config()->set('services.github.agent_token', null);

        return null;
    },
]);

it('tells the start dialog whether it can draft', function () {
    [$user, $issue] = draftableAgentTicket();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canCheckReadiness', true)->where('agentRepository', 'Ezomic/tracker'));
});

it('asks Claude with the drafting model and a one-field schema, and trims the answer', function () {
    config()->set('services.anthropic.key', 'sk-test');
    config()->set('services.anthropic.model', 'claude-opus-5-5');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => '{"context":"  - Gebruik nepdata.  ","criteria":{"goal":"met","result":"met","acceptance":"met","roles":"n/a","data":"met","errors":"partial","consistency":"met","buildable":"met"}}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));
    $stack->push(Middleware::history($history));

    $text = (new ClaudeAgentContextDrafter(new Guzzle(['handler' => $stack])))->draft('# TRACK-1 Export', new ClaudeUsageTag(ClaudeUsageTag::AGENT_CONTEXT, null, null));

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    expect(ClaudeUsage::query()->sole()->feature)->toBe('agent_context');
    expect($text)->toBe(['context' => '- Gebruik nepdata.', 'criteria' => ['goal' => 'met', 'result' => 'met', 'acceptance' => 'met', 'roles' => 'n/a', 'data' => 'met', 'errors' => 'partial', 'consistency' => 'met', 'buildable' => 'met']])
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['system'])->toContain('coding agent')
        ->and($body['output_config']['format']['schema']['required'])->toBe(['context', 'criteria']);
});

it('fails on an unreadable or cut-off answer', function (string $text, string $stopReason) {
    config()->set('services.anthropic.key', 'sk-test');
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => $stopReason, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));

    (new ClaudeAgentContextDrafter(new Guzzle(['handler' => $stack])))->draft('# TRACK-1', new ClaudeUsageTag(ClaudeUsageTag::AGENT_CONTEXT, null, null));
})->throws(AgentContextDraftFailed::class)->with([
    'not json' => ['Here you go', 'end_turn'],
    'no context field' => ['{"text":"x","criteria":{}}', 'end_turn'],
    'no ratings' => ['{"context":"- Use fake data."}', 'end_turn'],
    'cut off' => ['{"context":"- Use', 'max_tokens'],
    'refused' => ['', 'refusal'],
]);

it('fails when Claude cannot be reached', function () {
    config()->set('services.anthropic.key', 'sk-test');
    $stack = HandlerStack::create(new MockHandler([new ConnectException('down', new Request('POST', 'https://api.anthropic.com/v1/messages'))]));

    (new ClaudeAgentContextDrafter(new Guzzle(['handler' => $stack])))->draft('# TRACK-1', new ClaudeUsageTag(ClaudeUsageTag::AGENT_CONTEXT, null, null));
})->throws(AgentContextDraftFailed::class, 'api_error');

it('drafts for a clean run without what earlier runs left on the ticket, as a draft of its own', function () {
    [$user, $issue] = draftableAgentTicket();
    $issue->comments()->create(['user_id' => null, 'author_name' => 'Claude', 'body' => 'Claude stopped. Old notes.', 'from_agent_run' => true]);
    $issue->comments()->create(['user_id' => $user->id, 'body' => 'Use a CSV.']);
    $drafter = fakeContextDrafter('- Start over.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context")->assertOk();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context", ['clean' => true])->assertOk();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/agent/context", ['clean' => true])->assertOk();

    expect($drafter->tickets)->toHaveCount(2)
        ->and($drafter->tickets[0])->toContain('Old notes.')->toContain('Use a CSV.')
        ->and($drafter->tickets[1])->not->toContain('Old notes.')->toContain('Use a CSV.');
});
