<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\ClaudeUsage;
use App\Models\Issue;
use App\Services\Chat\ClaudeTicketChat;
use App\Services\Chat\TicketChat;
use App\Services\Chat\TicketChatFailed;
use App\Services\Readiness\ReadinessChecker;
use App\Support\ChatBudget;
use App\Support\ClaudeUsageTag;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeReadinessChecker;
use Tests\Fakes\FakeTicketChat;

/**
 * A ticket with Claude switched on, its owner, and Claude answering the chat with $result.
 *
 * @param  array{reply: string, description: string|null, technical: string|null}|TicketChatFailed  $result
 * @return array{0: User, 1: Issue, 2: FakeTicketChat, 3: FakeReadinessChecker}
 */
function chatTicket(array|TicketChatFailed $result = ['reply' => 'It exports every lane.', 'description' => null, 'technical' => null]): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['claude_enabled' => true]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export the board to PDF', 'description' => 'Add an export button.']);
    $chat = new FakeTicketChat($result);
    app()->instance(TicketChat::class, $chat);
    $checker = new FakeReadinessChecker(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'gaps' => []]);
    app()->instance(ReadinessChecker::class, $checker);

    return [$user, $issue, $chat, $checker];
}

it('keeps the message and Claude\'s reply, and shows them on the AI tab', function () {
    [$user, $issue, $chat] = chatTicket();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => '  What goes in the PDF?  '])->assertRedirect()->assertSessionHasNoErrors();

    expect($issue->chatMessages()->orderBy('id')->get(['role', 'user_id', 'body'])->toArray())->toBe([
        ['role' => 'person', 'user_id' => $user->id, 'body' => 'What goes in the PDF?'],
        ['role' => 'claude', 'user_id' => null, 'body' => 'It exports every lane.'],
    ])
        ->and($chat->calls[0]['message'])->toBe('What goes in the PDF?')
        ->and($chat->calls[0]['mayEdit'])->toBeTrue()
        ->and($chat->calls[0]['context'])->toContain("<ticket>\n# {$issue->identifier} Export the board to PDF")->not->toContain('<chat>');

    $this->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('chat.0.body', 'What goes in the PDF?')
        ->where('chat.0.author', $user->name)
        ->where('chat.1.role', 'claude')
        ->where('chat.1.changed', []));
});

it('gives Claude the last check and the chat so far', function () {
    [$user, $issue, $chat] = chatTicket();
    $issue->forceFill(['readiness' => ['ready' => false, 'summary' => 'Almost.', 'missing' => [], 'questions' => [], 'gaps' => [
        ['criterion' => 'roles', 'problem' => 'Who may export', 'question' => 'Who may export?', 'suggestion' => 'Admins only.', 'kind' => 'domain', 'repository' => '', 'waits_on' => ''],
        ['criterion' => 'result', 'problem' => 'The layout', 'question' => '', 'suggestion' => '', 'kind' => 'domain', 'repository' => '', 'waits_on' => ''],
    ], 'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false]])->saveQuietly();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'First'])->assertRedirect();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Second'])->assertRedirect();

    expect($chat->calls[1]['context'])
        ->toContain("<check>\nSummary: Almost.\n- roles: Who may export Question: Who may export? Suggested: Admins only.\n- result: The layout\n</check>")
        ->toContain("<chat>\n{$user->name}: First\n\nClaude: It exports every lane.\n</chat>");
});

it('saves a change Claude makes, keeps the text before it, checks the ticket again and can undo it', function () {
    [$user, $issue, , $checker] = chatTicket(['reply' => 'Split it.', 'description' => 'Users export the board.', 'technical' => 'Use dompdf.']);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Split this ticket'])->assertRedirect();

    $issue->refresh();
    $reply = $issue->chatMessages()->where('role', 'claude')->sole();
    expect($issue->only(['description', 'technical']))->toBe(['description' => 'Users export the board.', 'technical' => 'Use dompdf.'])
        ->and($reply->change)->toBe([
            'description' => ['before' => 'Add an export button.', 'after' => 'Users export the board.'],
            'technical' => ['before' => null, 'after' => 'Use dompdf.'],
        ])
        ->and($issue->descriptionRevisions()->where('reason', 'before_chat')->sole()->description)->toBe('Add an export button.')
        ->and($checker->tickets)->toHaveCount(1)
        ->and($checker->tickets[0])->toContain("## Technical\n\nUse dompdf.")
        ->and($issue->readiness['summary'])->toBe('Clear.');

    $this->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('chat.1.changed', ['description', 'technical'])
        ->where('chat.1.undone', false));

    $this->post("/issues/{$issue->identifier}/chat/{$reply->id}/undo")->assertRedirect()->assertSessionHasNoErrors();

    expect($issue->refresh()->only(['description', 'technical']))->toBe(['description' => 'Add an export button.', 'technical' => null])
        ->and($reply->refresh()->undone_at)->not->toBeNull()
        ->and($checker->tickets)->toHaveCount(2);
    $this->post("/issues/{$issue->identifier}/chat/{$reply->id}/undo")->assertNotFound();
});

it('leaves a part that changed since alone when undoing', function () {
    [$user, $issue] = chatTicket(['reply' => 'Done.', 'description' => 'Users export the board.', 'technical' => null]);
    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Rewrite it'])->assertRedirect();
    $issue->refresh()->forceFill(['description' => 'Edited by hand.'])->save();
    $reply = $issue->chatMessages()->where('role', 'claude')->sole();

    $this->post("/issues/{$issue->identifier}/chat/{$reply->id}/undo")->assertSessionHasErrors('chat');

    expect($issue->refresh()->description)->toBe('Edited by hand.');
});

it('stores no change when Claude returns the text as it was', function () {
    [$user, $issue, , $checker] = chatTicket(['reply' => 'Nothing to change.', 'description' => 'Add an export button.', 'technical' => null]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Anything?'])->assertRedirect();

    expect($issue->chatMessages()->where('role', 'claude')->sole()->change)->toBeNull()
        ->and($checker->tickets)->toBe([]);
});

it('does not let Claude change a ticket that is being built', function () {
    [$user, $issue, $chat] = chatTicket(['reply' => 'Later.', 'description' => null, 'technical' => null]);
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/x/runs/9', 'run_id' => 9, 'repository' => 'acme/app'], $user->id);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Change it'])->assertRedirect();

    expect($chat->calls[0]['mayEdit'])->toBeFalse();
});

it('keeps nothing and says so when Claude cannot answer, so the message can be sent again', function () {
    [$user, $issue] = chatTicket(new TicketChatFailed('api_error'));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertSessionHasErrors('chat');

    expect($issue->chatMessages()->count())->toBe(0);
});

it('stops the chat for the day once the project used its budget', function () {
    [$user, $issue, $chat] = chatTicket();
    Cache::put("chat-budget:{$issue->project_id}:".now()->toDateString(), ChatBudget::DAILY_LIMIT);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertSessionHasErrors('chat');

    expect($chat->calls)->toBe([]);
});

it('only lets people who may edit the ticket chat, and not on an epic', function () {
    [$user, $issue] = chatTicket();
    $reader = member($issue->project, ProjectLevel::Read);

    $this->actingAs($reader)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertForbidden();

    Issue::factory()->create(['project_id' => $issue->project_id, 'parent_id' => $issue->id]);
    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertForbidden();
});

it('validates the message', function (mixed $message) {
    [$user, $issue] = chatTicket();

    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => $message])->assertSessionHasErrors('message');
})->with([[''], [null], [str_repeat('a', 4001)]]);

it('only undoes a reply of this ticket that changed it', function () {
    [$user, $issue] = chatTicket();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertRedirect();
    $reply = $issue->chatMessages()->where('role', 'claude')->sole();
    $other = Issue::factory()->create(['project_id' => $issue->project_id]);

    $this->post("/issues/{$issue->identifier}/chat/{$reply->id}/undo")->assertNotFound();
    $this->post("/issues/{$other->identifier}/chat/{$reply->id}/undo")->assertNotFound();
});

it('shows what the build did between the messages, oldest first', function () {
    [$user, $issue] = chatTicket();
    $this->travel(-1)->hours();
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/x/runs/9', 'run_id' => 9], $user->id);
    $issue->recordActivity('renamed', ['to' => 'Not shown']);
    $this->travelBack();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/chat", ['message' => 'Hello'])->assertRedirect();

    $this->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->has('chat', 3)
        ->where('chat.0.kind', 'event')
        ->where('chat.0.type', 'agent_started')
        ->where('chat.1.kind', 'message'));
});

it('asks Claude with the chat model, a strict schema and the ticket kept out of tracing, and records the cost', function () {
    config()->set(['services.anthropic.key' => 'sk-test', 'services.anthropic.chat_model' => 'claude-sonnet-5-5']);
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => '{"reply":" Done. ","description":" New text. ","technical":""}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 800, 'output_tokens' => 50],
    ]))]));
    $stack->push(Middleware::history($history));

    $answer = (new ClaudeTicketChat(new Client(['handler' => $stack])))->reply('<ticket>x</ticket>', 'Shorter please', true, new ClaudeUsageTag('chat', null, null));

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    expect($answer)->toBe(['reply' => 'Done.', 'description' => 'New text.', 'technical' => null])
        ->and($body['model'])->toBe('claude-sonnet-5-5')
        ->and($body['messages'][0]['content'])->toBe("<ticket>x</ticket>\n\n<message>\nShorter please\n</message>")
        ->and($body['output_config']['format']['schema']['required'])->toBe(['reply', 'description', 'technical'])
        ->and($body['system'])->toContain('Product and business answers belong in the description, technical ones in the technical part')
        ->and($body['system'])->not->toContain('is being built right now')
        ->and(ClaudeUsage::query()->sole()->only(['feature', 'input_tokens']))->toBe(['feature' => 'chat', 'input_tokens' => 800]);
});

it('drops any change Claude returns for a ticket that is being built, and fails on an empty reply', function () {
    config()->set('services.anthropic.key', 'sk-test');
    $reply = fn (string $text, string $stop = 'end_turn'): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]));
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        $reply('{"reply":"Later.","description":"Changed anyway.","technical":"Too."}'),
        $reply('{"reply":"  ","description":"","technical":""}'),
        $reply('{"reply":"Cut off'),
    ]));
    $stack->push(Middleware::history($history));
    $chat = new ClaudeTicketChat(new Client(['handler' => $stack]));
    $tag = new ClaudeUsageTag('chat', null, null);

    expect($chat->reply('x', 'Change it', false, $tag))->toBe(['reply' => 'Later.', 'description' => null, 'technical' => null])
        ->and(json_decode((string) $history[0]['request']->getBody(), true)['system'])->toContain('is being built right now');
    expect(fn () => $chat->reply('x', 'y', true, $tag))->toThrow(TicketChatFailed::class, 'unreadable');
    expect(fn () => $chat->reply('x', 'y', true, $tag))->toThrow(TicketChatFailed::class, 'unreadable');
});
