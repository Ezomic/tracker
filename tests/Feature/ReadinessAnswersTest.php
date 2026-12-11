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
function answerableTicket(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['claude_enabled' => true]);
    $issue = Issue::factory()->create([
        'project_id' => $project->id,
        'title' => 'Export to PDF',
        'description' => "## Goal\n\nExport the board.\n\n## Open questions\n\n- Who may export?",
    ]);

    return [$user, $issue, $project];
}

function fakeFolder(string|TicketImproveFailed $result): FakeTicketImprover
{
    $improver = new FakeTicketImprover($result);
    app()->instance(TicketImprover::class, $improver);

    return $improver;
}

it('works the accepted answers into the ticket text and leaves saving to the person', function () {
    [$user, $issue] = answerableTicket();
    $improver = fakeFolder("## Goal\n\nExport the board. Only admins export.\n\n## Decisions\n\n- **Who may export?** Admins only.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", [
        'description' => "## Goal\n\nExport the board, typed just now.\n\n## Open questions\n\n- Who may export?",
        'answers' => [['question' => 'Who may export?', 'answer' => 'Admins only.']],
    ])->assertOk()->assertExactJson(['description' => "## Goal\n\nExport the board. Only admins export.\n\n## Decisions\n\n- **Who may export?** Admins only."]);

    expect($issue->refresh()->description)->toContain('## Open questions')
        ->and($improver->folded)->toHaveCount(1)
        ->and($improver->folded[0]['ticket'])->toContain('Export to PDF')->toContain('typed just now')->not->toContain('Export the board.')
        ->and($improver->folded[0]['answers'])->toBe([['question' => 'Who may export?', 'answer' => 'Admins only.']]);
});

it('leaves the title heading Claude echoes out of the description, also copies an earlier fold left behind', function () {
    [$user, $issue] = answerableTicket();
    $heading = "# {$issue->identifier} Export to PDF";
    $improver = fakeFolder("{$heading}\n\n## {$issue->identifier}  export to pdf\n\n## Goal\n\nExport the board.\n\n# {$issue->identifier} Export to PDF stays when it is not at the top.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", [
        'description' => "{$heading}\n\n{$heading}\n\n## Goal\n\nExport the board.",
        'answers' => [['question' => 'Who may export?', 'answer' => 'Admins only.']],
    ])->assertOk()->assertExactJson(['description' => "## Goal\n\nExport the board.\n\n# {$issue->identifier} Export to PDF stays when it is not at the top."]);

    expect(substr_count($improver->folded[0]['ticket'], $heading))->toBe(1);
});

it('keeps a first heading that is not the title', function () {
    [$user, $issue] = answerableTicket();
    fakeFolder("# Export to PDF and CSV\n\nBoth.");

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", [
        'description' => 'Export.',
        'answers' => [['question' => 'Which formats?', 'answer' => 'PDF and CSV.']],
    ])->assertOk()->assertExactJson(['description' => "# Export to PDF and CSV\n\nBoth."]);
});

it('answers 502 when Claude fails, so the page can add the answers itself', function () {
    [$user, $issue] = answerableTicket();
    fakeFolder(new TicketImproveFailed('api_error'));

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", [
        'description' => 'Export the board.',
        'answers' => [['question' => 'Who may export?', 'answer' => 'Admins only.']],
    ])->assertStatus(502)->assertJsonPath('message', __('Claude could not work the answers into the ticket. They were added under Decisions instead.'));
});

it('needs at least one answer with a question and an answer', function (array $answers) {
    [$user, $issue] = answerableTicket();
    $improver = fakeFolder('Unused.');

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", ['description' => 'Export the board.', 'answers' => $answers])
        ->assertUnprocessable();

    expect($improver->folded)->toBe([]);
})->with([
    'none' => [[]],
    'no answer' => [[['question' => 'Who may export?', 'answer' => ' ']]],
    'no question' => [[['question' => '', 'answer' => 'Admins only.']]],
]);

it('needs the text from the editor, which may be empty', function () {
    [$user, $issue] = answerableTicket();
    $improver = fakeFolder('Folded.');
    $answers = [['question' => 'Who may export?', 'answer' => 'Admins only.']];

    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", ['answers' => $answers])->assertUnprocessable();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", ['description' => null, 'answers' => $answers])->assertOk();

    expect($improver->folded)->toHaveCount(1)
        ->and($improver->folded[0]['ticket'])->toBe("# {$issue->identifier} Export to PDF\n\n");
});

it('refuses readers and organizations without Claude', function () {
    [$user, $issue, $project] = answerableTicket();
    $improver = fakeFolder('Unused.');
    $answers = ['description' => 'Export the board.', 'answers' => [['question' => 'Who may export?', 'answer' => 'Admins only.']]];

    $this->actingAs(member($project, ProjectLevel::Read))->postJson("/issues/{$issue->identifier}/readiness/answers", $answers)->assertForbidden();

    $project->organization->forceFill(['ai_drafting_enabled' => false])->save();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/readiness/answers", $answers)->assertForbidden();

    expect($improver->folded)->toBe([]);
});

it('asks Claude to change only what the answers settle and to keep them as decisions', function () {
    config()->set('services.anthropic.key', 'sk-test');
    config()->set('services.anthropic.model', 'claude-opus-5-5');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => '{"description":"  ## Doel\nExport.  "}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));
    $stack->push(Middleware::history($history));

    $text = (new ClaudeTicketImprover(new Guzzle(['handler' => $stack])))->fold(
        "# TRACK-1 Export\n\n## Open questions\n\n- Who may export?",
        [['question' => 'Who may export?', 'answer' => 'Admins only.']],
        new ClaudeUsageTag('improve', null, null),
    );

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    $sent = $body['messages'][0]['content'];
    expect($text)->toBe("## Doel\nExport.")
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['system'])->toContain('Decisions')->toContain('Keep everything else')->toContain('do not put it in the description')
        ->and($body['system'])->toContain('do not add statements of your own about how existing code behaves or what uses something')
        ->and(is_string($sent) ? $sent : json_encode($sent))->toContain("<ticket>\n# TRACK-1 Export")->toContain("<accepted_answers>\n- **Who may export?** Admins only.\n</accepted_answers>")
        ->and($body['output_config']['format']['schema']['required'])->toBe(['description']);
});
