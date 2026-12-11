<?php

declare(strict_types=1);

use App\Models\Organization;
use App\Services\Integrations;
use App\Services\Readiness\ClaudeReadinessChecker;
use App\Support\ClaudeKey;
use App\Support\ClaudeUsageTag;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

beforeEach(function () {
    config()->set('services.anthropic.key', 'sk-ant-server');
});

it('uses the organization\'s own key before anything else', function () {
    $trusted = trustForDocsSync();
    $trusted->forceFill(['anthropic_api_key' => 'sk-ant-own'])->save();

    expect(ClaudeKey::for($trusted->id))->toBe('sk-ant-own')
        ->and(ClaudeKey::usesServerKey($trusted))->toBeFalse();
});

it('gives the server\'s key only to the trusted organization', function () {
    $trusted = trustForDocsSync();
    $other = Organization::factory()->create();

    expect(ClaudeKey::for($trusted->id))->toBe('sk-ant-server')
        ->and(ClaudeKey::usesServerKey($trusted))->toBeTrue()
        ->and(ClaudeKey::for($other->id))->toBeNull()
        ->and(ClaudeKey::usesServerKey($other))->toBeFalse()
        ->and(ClaudeKey::for(null))->toBeNull();
});

it('gives the server\'s key to every organization on an install that trusts none, as before', function () {
    $organization = Organization::factory()->create();

    expect(ClaudeKey::for($organization->id))->toBe('sk-ant-server')
        ->and(ClaudeKey::for(null))->toBe('sk-ant-server');
});

it('has no key at all without a server key or one of its own', function (mixed $server) {
    config()->set('services.anthropic.key', $server);
    $organization = Organization::factory()->create();

    expect(ClaudeKey::for($organization->id))->toBeNull();

    $organization->forceFill(['anthropic_api_key' => '  '])->save();
    expect(ClaudeKey::for($organization->id))->toBeNull();
})->with([[null], [''], ['   ']]);

it('lets an organization with its own key use Claude, and one without none, once a trusted one exists', function () {
    trustForDocsSync();
    $own = Organization::factory()->create(['ai_drafting_enabled' => true]);
    $own->forceFill(['anthropic_api_key' => 'sk-ant-own'])->save();
    $none = Organization::factory()->create(['ai_drafting_enabled' => true]);

    expect(app(Integrations::class)->drafting($own))->toBeTrue()
        ->and(app(Integrations::class)->drafting($none))->toBeFalse();
});

it('sends the organization\'s own key to Anthropic', function () {
    trustForDocsSync();
    $organization = Organization::factory()->create();
    $organization->forceFill(['anthropic_api_key' => 'sk-ant-kevin'])->save();
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => '{"criteria":{},"summary":"x","gaps":[]}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]))]));
    $stack->push(Middleware::history($history));

    (new ClaudeReadinessChecker(new Client(['handler' => $stack])))->check('# X', new ClaudeUsageTag('readiness', null, $organization->id));

    expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer sk-ant-kevin');
});
