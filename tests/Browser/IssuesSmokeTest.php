<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Enums\OrganizationRole;
use App\Models\Project;
use Illuminate\Support\Facades\Http;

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

it('shows the repository plan when starting Claude, with another repository behind a link', function () {
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    trustForDocsSync($organization);
    $project = projectInOrganization($organization, $user, [
        'key' => 'TWO',
        'github_repos' => ['https://github.com/Acme/app', 'https://github.com/Acme/admin', 'https://github.com/Acme/infra'],
        'agent_repo' => 'https://github.com/Acme/app',
    ]);
    $issue = (new CreateIssueAction)->handle($project, 'Pick a category', IssueType::Feature);
    $issue->forceFill(['readiness' => [
        'ready' => true, 'can_start' => true, 'score' => 100, 'summary' => 'Clear.', 'missing' => [], 'questions' => [],
        'repositories' => ['Acme/app', 'Acme/admin'], 'fingerprint' => $issue->readinessFingerprint(),
        'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    $this->actingAs($user);

    visit("/issues/{$issue->identifier}?tab=ai")
        ->click('Let AI build this ticket')
        ->assertSee('Build plan')
        ->assertSee('Claude starts here now')
        ->assertSee('Starts by itself once the app pull request is merged')
        ->assertMissing("#agent-repository-{$issue->identifier}")
        ->click('@agent-plan-override')
        ->assertVisible("#agent-repository-{$issue->identifier}")
        ->assertDontSee('Build plan')
        ->assertNoJavascriptErrors();
});

it('narrows the board to the ticket number typed in', function () {
    $project = Project::factory()->create(['key' => 'THI', 'name' => 'Acme Software']);
    $user = member($project);
    $first = (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);
    $second = (new CreateIssueAction)->handle($project, 'Export the board', IssueType::Feature);

    $this->actingAs($user);

    visit('/THI/board')
        ->assertSee('Rotate the deploy token')
        ->assertSee('Export the board')
        ->type('@board-ticket-filter', $second->identifier)
        ->assertSee('Export the board')
        ->assertDontSee('Rotate the deploy token')
        ->keys('@board-ticket-filter', 'Escape')
        ->assertSee('Rotate the deploy token')
        ->assertNoJavascriptErrors();

    expect($first->identifier)->toBe('THI-1');
});

it('shows a running build on the AI tab and locks the ticket while it runs', function () {
    config()->set('services.anthropic.key', 'test-key');
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    trustForDocsSync($organization);
    $project = projectInOrganization($organization, $user, [
        'key' => 'THI',
        'claude_enabled' => true,
        'github_repos' => ['https://github.com/Acme/admin'],
        'agent_repo' => 'https://github.com/Acme/admin',
    ]);
    $issue = (new CreateIssueAction)->handle($project, 'Rotate the deploy token', IssueType::Fix);
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/Acme/admin/actions/runs/7', 'run_id' => 7, 'repository' => 'acme/admin', 'moved' => false, 'branch' => 'feature/x'], $user->id);
    Http::fake(['api.github.com/repos/acme/admin/actions/runs/7/jobs*' => Http::response(['jobs' => [
        ['name' => 'build', 'status' => 'in_progress', 'conclusion' => null, 'steps' => [
            ['name' => 'Build the work item with Claude', 'status' => 'in_progress', 'conclusion' => null],
        ]],
    ]])]);

    $this->actingAs($user);

    visit("/issues/{$issue->identifier}?tab=ai")
        ->assertVisible('@agent-progress')
        ->assertSee('Claude is building this ticket in admin')
        ->assertSee('Build the work item with Claude')
        ->assertVisible('@agent-busy')
        ->assertAttribute('@agent-start', 'disabled', '')
        ->click('@issue-tab-details')
        ->assertAttribute('@issue-title', 'readonly', '')
        ->assertNoJavascriptErrors();
});
