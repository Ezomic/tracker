<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\Improving\ClaudeTicketImprover;
use App\Services\Improving\TicketImproveFailed;
use App\Services\Improving\TicketImprover;
use App\Support\ClaudeUsageTag;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tests\Fakes\FakeTicketImprover;

/**
 * @return array{0: User, 1: Issue, 2: Project}
 */
function improvableTicket(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['claude_enabled' => true]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export to PDF', 'description' => 'Add an export button.']);

    return [$user, $issue, $project];
}

function fakeImprover(string|TicketImproveFailed $result): FakeTicketImprover
{
    $improver = new FakeTicketImprover($result);
    app()->instance(TicketImprover::class, $improver);

    return $improver;
}

it('returns a proposal without changing the ticket', function () {
    [$user, $issue] = improvableTicket();
    $improver = fakeImprover("## Goal\nExport the board.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")
        ->assertOk()
        ->assertExactJson(['description' => "## Goal\nExport the board."]);

    expect($issue->refresh()->description)->toBe('Add an export button.')
        ->and($improver->tickets[0])->toContain('Export to PDF')->toContain('Add an export button.');
});

it('leaves the title heading out of the proposal', function () {
    [$user, $issue] = improvableTicket();
    fakeImprover("# {$issue->identifier} Export to PDF\n\n## Goal\nExport the board.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")
        ->assertOk()
        ->assertExactJson(['description' => "## Goal\nExport the board."]);
});

it('recognises a title heading with regex characters and extra spaces, and keeps other text', function () {
    [$user, $issue] = improvableTicket();
    $issue->update(['title' => 'Fix (a) + b? [1/2]']);
    fakeImprover("  ###  {$issue->identifier}   fix (a)  + b? [1/2]  \n\nBody.\n\nFix (a) + b? [1/2]");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")
        ->assertOk()
        ->assertExactJson(['description' => "Body.\n\nFix (a) + b? [1/2]"]);
});

it('sends what the last check found missing along', function () {
    [$user, $issue] = improvableTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => ['The columns'], 'questions' => ['Who may export?'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $improver = fakeImprover('Better.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")->assertOk();

    expect($improver->tickets[0])->toContain('- Missing: The columns')->toContain('- Question: Who may export?');
});

it('sends what the last check found missing along, also when the ticket can start', function () {
    [$user, $issue] = improvableTicket();
    $issue->forceFill(['readiness' => [
        'ready' => true, 'summary' => 'Can start.', 'missing' => ['The admin sections are out of date'], 'questions' => ['May the admin sections go?'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $improver = fakeImprover('Better.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")->assertOk();

    expect($improver->tickets[0])->toContain('- Missing: The admin sections are out of date')->toContain('- Question: May the admin sections go?');
});

it('answers 502 with a message when Claude fails', function () {
    [$user, $issue] = improvableTicket();
    fakeImprover(new TicketImproveFailed('api_error'));

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")
        ->assertStatus(502)
        ->assertJsonPath('message', __('Claude could not improve this ticket. Try again in a moment.'));
});

it('refuses readers and organizations without Claude', function () {
    [$user, $issue, $project] = improvableTicket();
    $improver = fakeImprover('Better.');

    $this->actingAs(member($project, ProjectLevel::Read))->postJson("/issues/{$issue->identifier}/improve")->assertForbidden();

    $project->organization->forceFill(['ai_drafting_enabled' => false])->save();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")->assertForbidden();

    expect($improver->tickets)->toBe([]);
});

it('asks Claude with the drafting model and a one-field schema', function () {
    config()->set('services.anthropic.key', 'sk-test');
    config()->set('services.anthropic.model', 'claude-opus-5-5');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => '{"description":"  ## Doel\nExport.  "}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));
    $stack->push(Middleware::history($history));

    $text = (new ClaudeTicketImprover(new Guzzle(['handler' => $stack])))->improve('# TRACK-1 Export', new ClaudeUsageTag('improve', null, null));

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    expect($text)->toBe("## Doel\nExport.")
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['system'])->toContain('Assumption:')
        ->and($body['system'])->toContain('Never state as a fact how existing code behaves or what uses something')
        ->and($body['system'])->toContain('ask about it under Open questions, naming the ticket that fixed it')
        ->and($body['output_config']['format']['schema']['required'])->toBe(['description']);
});

it('fails on an empty or unreadable answer', function (string $text) {
    config()->set('services.anthropic.key', 'sk-test');
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));

    (new ClaudeTicketImprover(new Guzzle(['handler' => $stack])))->improve('# TRACK-1', new ClaudeUsageTag('improve', null, null));
})->throws(TicketImproveFailed::class)->with(['empty' => '{"description":"   "}', 'not json' => 'Here you go']);
