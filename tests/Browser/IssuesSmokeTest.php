<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Models\Project;

it('keeps the Claude features on an AI tab that the URL remembers', function () {
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => 'THI', 'claude_enabled' => true]);
    $issue = (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);

    $this->actingAs($user);

    visit("/issues/{$issue->identifier}")
        ->assertVisible('@issue-tab-details')
        ->assertDontSee('Ready to build?')
        ->click('@issue-tab-ai')
        ->assertSee('Ready to build?')
        ->assertQueryStringHas('tab', 'ai')
        ->assertNoJavascriptErrors();

    visit("/issues/{$issue->identifier}?tab=ai")
        ->assertSee('Ready to build?')
        ->click('@issue-tab-details')
        ->assertDontSee('Ready to build?')
        ->assertQueryStringMissing('tab')
        ->assertNoJavascriptErrors();
});

it('shows no AI tab when Claude is off for the project', function () {
    $project = Project::factory()->create(['key' => 'THI', 'name' => 'Acme Software']);
    $user = member($project);
    $issue = (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);

    $this->actingAs($user);

    visit("/issues/{$issue->identifier}?tab=ai")
        ->assertSee('Activity')
        ->assertMissing('@issue-tab-ai')
        ->assertDontSee('Ready to build?')
        ->assertNoJavascriptErrors();
});

it('shows an issue without time tracking or billing controls', function () {
    $project = Project::factory()->create(['key' => 'THI', 'name' => 'Acme Software']);
    $user = member($project);
    $issue = (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);

    $this->actingAs($user);

    visit("/issues/{$issue->identifier}")
        ->assertSee('THI-1')
        ->assertSee('Activity')
        ->assertDontSee('Invoiceable')
        ->assertDontSee('Add estimate')
        ->assertNoJavascriptErrors();
});

it('shows the issues list to a signed-in member', function () {
    $project = Project::factory()->create(['key' => 'THI', 'name' => 'Acme Software']);
    $user = member($project);
    (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);

    $this->actingAs($user);

    visit('/issues')
        ->assertSee('Rotate the deploy token')
        ->assertSee('THI-1')
        ->assertNoJavascriptErrors();
});
