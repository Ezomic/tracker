<?php

declare(strict_types=1);

use Anthropic\Messages\Base64ImageSource\MediaType;
use App\Enums\OrganizationRole;
use App\Models\Attachment;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Services\Improving\TicketImprover;
use App\Services\Readiness\ClaudeReadinessChecker;
use App\Services\Readiness\ReadinessChecker;
use App\Support\ClaudeUsageTag;
use App\Support\TicketImages;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeReadinessChecker;
use Tests\Fakes\FakeTicketImprover;

const AZURE_IMAGE_ID = '7e8d904c-d2fd-41ef-9644-a75e1aaf8c3a';

function pngBytes(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

function azureImageUrl(string $organization = 'acme', string $id = AZURE_IMAGE_ID): string
{
    return "https://dev.azure.com/{$organization}/d4565546-72ed-4a0c-a264-7096584ce648/_apis/wit/attachments/{$id}?fileName=Scherm%20afbeelding.png";
}

/**
 * @return array{0: Project, 1: Issue}
 */
function syncedTicket(string $description): array
{
    $project = Project::factory()->create();
    AzureSync::factory()->create(['project_id' => $project->id]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'description' => $description]);

    return [$project, $issue];
}

beforeEach(function () {
    Storage::fake(Attachment::DISK);
});

it('only takes attachment ids from the project\'s own Azure organization', function (string $url, ?string $id) {
    expect(TicketImages::azureAttachmentId($url, 'acme'))->toBe($id);
})->with([
    'own organization' => [azureImageUrl(), AZURE_IMAGE_ID],
    'without the project segment' => ['https://dev.azure.com/acme/_apis/wit/attachments/'.strtoupper(AZURE_IMAGE_ID), AZURE_IMAGE_ID],
    'organization in other case' => [azureImageUrl('ACME'), AZURE_IMAGE_ID],
    'another organization' => [azureImageUrl('evil'), null],
    'plain http' => [str_replace('https://', 'http://', azureImageUrl()), null],
    'another host' => [str_replace('dev.azure.com', 'dev.azure.com.evil.test', azureImageUrl()), null],
    'not an attachment id' => [azureImageUrl('acme', '..%2F..%2F_apis%2Fprojects'), null],
    'another endpoint' => ['https://dev.azure.com/acme/_apis/projects/'.AZURE_IMAGE_ID, null],
]);

it('finds image addresses in the description in order, once each', function () {
    expect(TicketImages::urls("Text ![a](https://x.test/1.png) and ![b]( <https://x.test/2.png> )\n![a again](https://x.test/1.png) [not an image](https://x.test/3.png)"))
        ->toBe(['https://x.test/1.png', 'https://x.test/2.png']);
});

it('reads the image type from the bytes, not the name', function () {
    expect(TicketImages::type(pngBytes()))->toBe(MediaType::IMAGE_PNG)
        ->and(TicketImages::type('<svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeNull()
        ->and(TicketImages::type('plain text'))->toBeNull();
});

it('sends the ticket\'s image attachments and its Azure images, and nothing else', function () {
    Http::fake(['dev.azure.com/*' => Http::response(pngBytes())]);
    [, $issue] = syncedTicket('See ![shot]('.azureImageUrl().') and ![other](https://evil.test/x.png) and ![theirs]('.azureImageUrl('evil').')');
    Storage::disk(Attachment::DISK)->put('attachments/shot.png', pngBytes());
    Storage::disk(Attachment::DISK)->put('attachments/notes.txt', 'notes');
    Attachment::factory()->create(['issue_id' => $issue->id, 'path' => 'attachments/shot.png', 'mime_type' => 'image/png', 'size' => 70]);
    Attachment::factory()->create(['issue_id' => $issue->id, 'path' => 'attachments/notes.txt']);

    $images = TicketImages::for($issue);

    expect($images)->toHaveCount(2)
        ->and($images[0])->toBe(['media_type' => MediaType::IMAGE_PNG, 'data' => base64_encode(pngBytes())]);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dev.azure.com/acme/_apis/wit/attachments/'.AZURE_IMAGE_ID.'?api-version=7.1'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode(':azure-secret-token')));
});

it('skips Azure images that fail, redirect, are too large or are no image', function (Closure $answer) {
    Http::fake(['dev.azure.com/*' => $answer]);
    [, $issue] = syncedTicket('![shot]('.azureImageUrl().')');

    expect(TicketImages::for($issue))->toBe([]);
})->with([
    'not found' => [fn () => fn () => Http::response('', 404)],
    'a redirect to a sign-in' => [fn () => fn () => Http::response('', 302, ['Location' => 'https://login.test'])],
    'too large' => [fn () => fn () => Http::response(str_repeat('a', TicketImages::MAX_BYTES + 1))],
    'an html page' => [fn () => fn () => Http::response('<html><body>Sign in</body></html>')],
]);

it('fetches nothing from Azure for a project without a sync, and stops at five images', function () {
    Http::fake(['dev.azure.com/*' => Http::response(pngBytes())]);
    $issue = Issue::factory()->create(['description' => '![shot]('.azureImageUrl().')']);
    expect(TicketImages::for($issue))->toBe([]);
    Http::assertNothingSent();

    $ids = array_map(fn (int $n): string => sprintf('00000000-0000-0000-0000-%012d', $n), range(1, 7));
    [, $synced] = syncedTicket(implode("\n", array_map(fn (string $id): string => '![x]('.azureImageUrl('acme', $id).')', $ids)));

    expect(TicketImages::for($synced))->toHaveCount(5);
    Http::assertSentCount(5);
});

it('hands the ticket\'s images to the readiness check and to Improve', function () {
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['claude_enabled' => true]);
    $issue = Issue::factory()->create(['project_id' => $project->id]);
    Storage::disk(Attachment::DISK)->put('attachments/shot.png', pngBytes());
    Attachment::factory()->create(['issue_id' => $issue->id, 'path' => 'attachments/shot.png', 'mime_type' => 'image/png', 'size' => 70]);
    app()->instance(ReadinessChecker::class, $checker = new FakeReadinessChecker(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]));
    app()->instance(TicketImprover::class, $improver = new FakeTicketImprover('Better.'));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();
    $this->actingAs($user)->postJson("/issues/{$issue->identifier}/improve")->assertOk();

    $expected = [['media_type' => MediaType::IMAGE_PNG, 'data' => base64_encode(pngBytes())]];
    expect($checker->images)->toBe([$expected])->and($improver->images)->toBe([$expected]);
});

it('puts the images before the ticket text in the request to Claude', function () {
    config()->set('services.anthropic.key', 'sk-test');
    config()->set('services.anthropic.readiness_model', 'claude-haiku-5-5');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => [['type' => 'text', 'text' => '{"ready":true,"score":100,"summary":"Clear.","missing":[],"questions":[],"suggestions":[]}']],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
    ]))]));
    $stack->push(Middleware::history($history));
    $image = ['media_type' => MediaType::IMAGE_PNG, 'data' => base64_encode(pngBytes())];

    (new ClaudeReadinessChecker(new Guzzle(['handler' => $stack])))->check('# T-1', new ClaudeUsageTag('readiness', null, null), [$image]);

    $body = json_decode((string) $history[0]['request']->getBody(), true);
    expect($body['messages'][0]['content'])->toBe([
        ['type' => 'image', 'source' => ['type' => 'base64', 'data' => base64_encode(pngBytes()), 'media_type' => 'image/png']],
        ['type' => 'text', 'text' => '# T-1'],
    ])->and($body['system'])->toContain('Images attached to the ticket or shown in its description come before the text');
});
