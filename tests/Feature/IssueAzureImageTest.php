<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Support\Facades\Http;

const LINKED_IMAGE = '7e8d904c-d2fd-41ef-9644-a75e1aaf8c3a';

function onePixelPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

/**
 * @return array{0: User, 1: Issue}
 */
function ticketWithAzureImage(bool $synced = true): array
{
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user);

    if ($synced) {
        AzureSync::factory()->create(['project_id' => $project->id]);
    }

    $issue = Issue::factory()->create([
        'project_id' => $project->id,
        'description' => 'Screen: ![shot](https://dev.azure.com/acme/d4565546-72ed-4a0c-a264-7096584ce648/_apis/wit/attachments/'.LINKED_IMAGE.'?fileName=a.png) and ![theirs](https://dev.azure.com/evil/_apis/wit/attachments/00000000-0000-0000-0000-000000000001)',
    ]);

    return [$user, $issue];
}

it('serves an Azure image the description links to, safely', function () {
    Http::fake(['dev.azure.com/*' => Http::response(onePixelPng())]);
    [$user, $issue] = ticketWithAzureImage();

    $response = $this->actingAs($user)->get("/issues/{$issue->identifier}/azure-images/".strtoupper(LINKED_IMAGE))->assertOk();

    expect($response->getContent())->toBe(onePixelPng());
    $response->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', 'sandbox');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=86400');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://dev.azure.com/acme/_apis/wit/attachments/'.LINKED_IMAGE.'?api-version=7.1');
});

it('refuses attachments the description does not link to, or from another organization', function (string $attachment) {
    Http::fake();
    [$user, $issue] = ticketWithAzureImage();

    $this->actingAs($user)->get("/issues/{$issue->identifier}/azure-images/{$attachment}")->assertNotFound();

    Http::assertNothingSent();
})->with([
    'not in the description' => ['11111111-2222-3333-4444-555555555555'],
    'another organization' => ['00000000-0000-0000-0000-000000000001'],
    'not an id' => ['..%2F..%2F_apis'],
]);

it('answers 404 without a sync, or when Azure gives no image', function (bool $synced, Closure $answer) {
    Http::fake(['dev.azure.com/*' => $answer]);
    [$user, $issue] = ticketWithAzureImage($synced);

    $this->actingAs($user)->get("/issues/{$issue->identifier}/azure-images/".LINKED_IMAGE)->assertNotFound();
})->with([
    'no sync' => [false, fn () => fn () => Http::response(onePixelPng())],
    'azure refuses' => [true, fn () => fn () => Http::response('', 401)],
    'not an image' => [true, fn () => fn () => Http::response('<html>Sign in</html>')],
]);

it('lets only people who may see the ticket load its images', function () {
    Http::fake(['dev.azure.com/*' => Http::response(onePixelPng())]);
    [, $issue] = ticketWithAzureImage();

    $this->actingAs(User::factory()->create())->get("/issues/{$issue->identifier}/azure-images/".LINKED_IMAGE)->assertForbidden();
    auth()->forgetGuards();
    $this->get("/issues/{$issue->identifier}/azure-images/".LINKED_IMAGE)->assertRedirect();

    Http::assertNothingSent();
});
