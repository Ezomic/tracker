<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\ClaudeKey;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    // The server's key, which every organization may use while none is trusted.
    config()->set('services.anthropic.key', 'sk-ant-server');
});

it('starts every organization with drafting off', function () {
    $organization = Organization::factory()->create();

    expect($organization->refresh()->ai_drafting_enabled)->toBeFalse();
});

it('shows the organization settings to owners and admins', function (OrganizationRole $role) {
    [$organization, $user] = organizationWith($role);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();

    $this->actingAs($user)->get('/settings/organization')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/Organization')
            ->where('organization', [
                'name' => $organization->name,
                'aiDraftingEnabled' => true,
                'anthropicKeyEnding' => null,
                'usesServerKey' => true,
            ]));
})->with([OrganizationRole::Owner, OrganizationRole::Admin]);

it('hides the organization settings from members and guests', function (OrganizationRole $role) {
    [, $user] = organizationWith($role);

    $this->actingAs($user)->get('/settings/organization')->assertForbidden();
})->with([OrganizationRole::Member, OrganizationRole::Guest]);

it('lets owners and admins switch drafting on and off', function (OrganizationRole $role) {
    [$organization, $user] = organizationWith($role);

    $this->actingAs($user)
        ->patch('/settings/organization', ['ai_drafting_enabled' => true])
        ->assertRedirect('/settings/organization');

    expect($organization->refresh()->ai_drafting_enabled)->toBeTrue();

    $this->actingAs($user)
        ->patch('/settings/organization', ['ai_drafting_enabled' => false])
        ->assertRedirect('/settings/organization');

    expect($organization->refresh()->ai_drafting_enabled)->toBeFalse();
})->with([OrganizationRole::Owner, OrganizationRole::Admin]);

it('forbids members and guests from switching drafting on', function (OrganizationRole $role) {
    [$organization, $user] = organizationWith($role);

    $this->actingAs($user)
        ->patch('/settings/organization', ['ai_drafting_enabled' => true])
        ->assertForbidden();

    expect($organization->refresh()->ai_drafting_enabled)->toBeFalse();
})->with([OrganizationRole::Member, OrganizationRole::Guest]);

it('only changes the organization the user has open', function () {
    [$mine, $user] = organizationWith();
    [$theirs] = organizationWith();
    $alsoMine = Organization::factory()->create();
    $alsoMine->members()->attach($user->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($user)
        ->withSession(['current_organization_id' => $mine->id])
        ->patch('/settings/organization', ['ai_drafting_enabled' => true])
        ->assertRedirect();

    expect($mine->refresh()->ai_drafting_enabled)->toBeTrue()
        ->and($theirs->refresh()->ai_drafting_enabled)->toBeFalse()
        ->and($alsoMine->refresh()->ai_drafting_enabled)->toBeFalse();
});

it('requires a yes or no', function (mixed $value) {
    [$organization, $user] = organizationWith();

    $this->actingAs($user)
        ->patch('/settings/organization', array_filter(['ai_drafting_enabled' => $value], fn ($each) => $each !== null))
        ->assertSessionHasErrors('ai_drafting_enabled');

    expect($organization->refresh()->ai_drafting_enabled)->toBeFalse();
})->with([
    'not a boolean' => ['yes please'],
    'a list' => [[true]],
]);

it('accepts the ways a form sends a boolean', function (mixed $value, bool $expected) {
    [$organization, $user] = organizationWith();
    $organization->forceFill(['ai_drafting_enabled' => ! $expected])->save();

    $this->actingAs($user)
        ->patch('/settings/organization', ['ai_drafting_enabled' => $value])
        ->assertSessionHasNoErrors();

    expect($organization->refresh()->ai_drafting_enabled)->toBe($expected);
})->with([
    'string one' => ['1', true],
    'string zero' => ['0', false],
    'integer one' => [1, true],
]);

it('ignores anything but the drafting switch', function () {
    [$organization, $user] = organizationWith();
    $name = $organization->name;

    $this->actingAs($user)
        ->patch('/settings/organization', ['ai_drafting_enabled' => true, 'name' => 'Hijacked', 'slug' => 'hijacked']);

    expect($organization->refresh()->name)->toBe($name);
});

it('requires a signed-in user', function () {
    $this->get('/settings/organization')->assertRedirect('/login');
    $this->patch('/settings/organization', ['ai_drafting_enabled' => true])->assertRedirect('/login');

    expect(User::count())->toBe(0);
});

it('keeps the organization\'s own key encrypted, never sends it to the page, and shows its last four characters', function () {
    [$organization, $user] = organizationWith();

    $this->actingAs($user)->patch('/settings/organization', ['anthropic_api_key' => ' sk-ant-api03-secret-abcd '])->assertSessionHasNoErrors();

    $stored = DB::table('organizations')->where('id', $organization->id)->value('anthropic_api_key');
    expect($organization->refresh()->anthropic_api_key)->toBe('sk-ant-api03-secret-abcd')
        ->and($stored)->not->toContain('secret')
        ->and($organization->toArray())->not->toHaveKey('anthropic_api_key');

    $response = $this->get('/settings/organization')->assertInertia(fn ($page) => $page
        ->where('organization.anthropicKeyEnding', 'abcd')
        ->where('organization.usesServerKey', false));
    expect($response->getContent())->not->toContain('secret');
});

it('only takes something that looks like an Anthropic key', function (mixed $key) {
    [$organization, $user] = organizationWith();

    $this->actingAs($user)->patch('/settings/organization', ['anthropic_api_key' => $key])->assertSessionHasErrors('anthropic_api_key');

    expect($organization->refresh()->anthropic_api_key)->toBeNull();
})->with([['sk-openai-123'], [['sk-ant-x']], ['sk-ant-'.str_repeat('a', 300)]]);

it('refuses to switch Claude on for an organization without a key, and says to add one', function () {
    [$organization, $user] = organizationWith();
    [$trusted] = organizationWith();
    trustForDocsSync($trusted);

    $this->actingAs($user)->patch('/settings/organization', ['ai_drafting_enabled' => true])
        ->assertSessionHasErrors(['ai_drafting_enabled' => 'Add your Anthropic API key first: Claude runs on your own key.']);

    expect($organization->refresh()->ai_drafting_enabled)->toBeFalse();

    $this->patch('/settings/organization', ['anthropic_api_key' => 'sk-ant-own-wxyz'])->assertSessionHasNoErrors();
    $this->patch('/settings/organization', ['ai_drafting_enabled' => true])->assertSessionHasNoErrors();

    expect($organization->refresh()->ai_drafting_enabled)->toBeTrue();
});

it('switches Claude off when the key it ran on is removed', function () {
    [$organization, $user] = organizationWith();
    trustForDocsSync();
    $organization->forceFill(['anthropic_api_key' => 'sk-ant-own', 'ai_drafting_enabled' => true])->save();

    $this->actingAs($user)->patch('/settings/organization', ['anthropic_api_key' => null])->assertSessionHasNoErrors();

    expect($organization->refresh()->only(['anthropic_api_key', 'ai_drafting_enabled']))->toBe(['anthropic_api_key' => null, 'ai_drafting_enabled' => false]);
});

it('keeps Claude on when the key is removed but the server\'s key may be used', function () {
    [$organization, $user] = organizationWith();
    $organization->forceFill(['anthropic_api_key' => 'sk-ant-own', 'ai_drafting_enabled' => true])->save();

    $this->actingAs($user)->patch('/settings/organization', ['anthropic_api_key' => null])->assertSessionHasNoErrors();

    expect($organization->refresh()->ai_drafting_enabled)->toBeTrue()
        ->and(ClaudeKey::usesServerKey($organization))->toBeTrue();
});
