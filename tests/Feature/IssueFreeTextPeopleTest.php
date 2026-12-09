<?php

declare(strict_types=1);

use App\Actions\BulkUpdateIssuesAction;
use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Enums\ProjectLevel;
use App\Models\Activity;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;

function namedIssue(Project $project, User $owner, ?User $assignee = null, ?string $assigneeName = null, ?string $reporterName = null): Issue
{
    return (new CreateIssueAction)->handle(
        $project,
        'An issue',
        IssueType::Feature,
        owner: $owner,
        assignee: $assignee,
        assigneeName: $assigneeName,
        reporterName: $reporterName,
    );
}

/**
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function issueForm(Issue $issue, array $fields): array
{
    return ['title' => $issue->title, 'type' => 'feature', 'priority' => 'none', ...$fields];
}

describe('creating from the web', function () {
    it('files with a typed-in reporter and assignee', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $creator = member($project);

        $this->actingAs($creator)->post('/issues', [
            'project_id' => $project->id,
            'title' => 'From a client',
            'type' => 'feature',
            'reporter_name' => 'Client Carla',
            'assignee_name' => 'Freelance Fred',
        ])->assertRedirect('/issues/THI-1');

        $issue = Issue::query()->sole();

        expect($issue->owner_id)->toBe($creator->id)
            ->and($issue->reporter_name)->toBe('Client Carla')
            ->and($issue->assignee_name)->toBe('Freelance Fred')
            ->and($issue->assignee_id)->toBeNull();
    });

    it('files assigned to a member', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $creator = member($project);
        $dev = member($project, ProjectLevel::Write);

        $this->actingAs($creator)->post('/issues', [
            'project_id' => $project->id,
            'title' => 'For a member',
            'type' => 'feature',
            'assignee_id' => $dev->id,
            'assignee_name' => '',
            'reporter_name' => '',
        ])->assertRedirect('/issues/THI-1');

        $issue = Issue::query()->sole();

        expect($issue->assignee_id)->toBe($dev->id)
            ->and($issue->assignee_name)->toBeNull()
            ->and($issue->reporter_name)->toBeNull();
    });

    it('rejects a member and a name together', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $creator = member($project);

        $this->actingAs($creator)->post('/issues', [
            'project_id' => $project->id,
            'title' => 'Both',
            'type' => 'feature',
            'assignee_id' => $creator->id,
            'assignee_name' => 'Freelance Fred',
        ])->assertSessionHasErrors('assignee_name');

        expect(Issue::query()->count())->toBe(0);
    });

    it('rejects an assignee who is not a member of the project', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $creator = member($project);
        $outsider = User::factory()->create();

        $this->actingAs($creator)->post('/issues', [
            'project_id' => $project->id,
            'title' => 'Outsider',
            'type' => 'feature',
            'assignee_id' => $outsider->id,
        ])->assertSessionHasErrors('assignee_id');
    });

    it('rejects names over 255 characters', function () {
        $project = Project::factory()->create(['key' => 'THI']);

        $this->actingAs(member($project))->post('/issues', [
            'project_id' => $project->id,
            'title' => 'Long',
            'type' => 'feature',
            'assignee_name' => str_repeat('a', 256),
            'reporter_name' => str_repeat('a', 256),
        ])->assertSessionHasErrors(['assignee_name', 'reporter_name']);
    });
});

describe('updating from the ticket page', function () {
    it('assigns a name and clears the member', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assignee: $owner);

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'assignee_id' => '',
            'assignee_name' => 'Freelance Fred',
        ]))->assertSessionHasNoErrors();

        $issue->refresh();

        expect($issue->assignee_id)->toBeNull()
            ->and($issue->assignee_name)->toBe('Freelance Fred')
            ->and(Activity::query()->where('type', 'assigned')->latest('id')->first()?->data)
            ->toBe(['to' => 'Freelance Fred']);
    });

    it('assigns a member and clears the name', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $dev = member($project, ProjectLevel::Write);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred');

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'assignee_id' => $dev->id,
            'assignee_name' => '',
        ]))->assertSessionHasNoErrors();

        $issue->refresh();

        expect($issue->assignee_id)->toBe($dev->id)
            ->and($issue->assignee_name)->toBeNull();
    });

    it('unassigns both', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred');

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'assignee_id' => '',
            'assignee_name' => '',
        ]))->assertSessionHasNoErrors();

        $issue->refresh();

        expect($issue->assignee_id)->toBeNull()
            ->and($issue->assignee_name)->toBeNull();
    });

    it('sets and clears the reporter name', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner);

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'reporter_name' => 'Client Carla',
        ]))->assertSessionHasNoErrors();

        expect($issue->refresh()->reporter_name)->toBe('Client Carla')
            ->and($issue->owner_id)->toBe($owner->id);

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'reporter_name' => '',
        ]))->assertSessionHasNoErrors();

        expect($issue->refresh()->reporter_name)->toBeNull();
    });

    it('rejects a member and a name together', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner);

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'assignee_id' => $owner->id,
            'assignee_name' => 'Freelance Fred',
        ]))->assertSessionHasErrors('assignee_name');

        expect($issue->refresh()->assignee_id)->toBeNull();
    });

    it('rejects names over 255 characters', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner);

        $this->actingAs($owner)->patch("/issues/{$issue->identifier}", issueForm($issue, [
            'assignee_name' => str_repeat('a', 256),
            'reporter_name' => str_repeat('a', 256),
        ]))->assertSessionHasErrors(['assignee_name', 'reporter_name']);
    });
});

describe('the api', function () {
    it('files with a typed-in reporter and assignee', function () {
        $project = Project::factory()->create(['key' => 'THI', 'next_number' => 0]);
        $creator = member($project);

        $this->actingAs($creator, 'sanctum')->postJson('/api/issues', [
            'project' => 'THI',
            'title' => 'From a client',
            'type' => 'feature',
            'reporter_name' => 'Client Carla',
            'assignee_name' => 'Freelance Fred',
        ])->assertCreated()->assertJson([
            'owner' => $creator->email,
            'reporter_name' => 'Client Carla',
            'assignee' => null,
            'assignee_name' => 'Freelance Fred',
        ]);
    });

    it('rejects a member and a name together on create', function () {
        $project = Project::factory()->create(['key' => 'THI', 'next_number' => 0]);
        $creator = member($project);

        $this->actingAs($creator, 'sanctum')->postJson('/api/issues', [
            'project' => 'THI',
            'title' => 'Both',
            'type' => 'feature',
            'assignee' => $creator->email,
            'assignee_name' => 'Freelance Fred',
        ])->assertUnprocessable()->assertJsonValidationErrors('assignee_name');
    });

    it('switches from a member to a name and back', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assignee: $owner);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'assignee_name' => 'Freelance Fred',
        ])->assertOk()->assertJson(['assignee' => null, 'assignee_name' => 'Freelance Fred']);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'assignee' => $owner->email,
        ])->assertOk()->assertJson(['assignee' => $owner->email, 'assignee_name' => null]);
    });

    it('unassigns a name with an empty assignee', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred');

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'assignee' => '',
        ])->assertOk()->assertJson(['assignee' => null, 'assignee_name' => null]);
    });

    it('leaves the names alone when a patch omits them', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred', reporterName: 'Client Carla');

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'title' => 'Renamed',
        ])->assertOk()->assertJson(['assignee_name' => 'Freelance Fred', 'reporter_name' => 'Client Carla']);
    });

    it('sets and clears the reporter name', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'reporter_name' => 'Client Carla',
        ])->assertOk()->assertJson(['reporter_name' => 'Client Carla', 'owner' => $owner->email]);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'reporter_name' => null,
        ])->assertOk()->assertJson(['reporter_name' => null]);
    });

    it('rejects names over 255 characters', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner);

        $this->actingAs($owner, 'sanctum')->patchJson("/api/issues/{$issue->identifier}", [
            'assignee_name' => str_repeat('a', 256),
            'reporter_name' => str_repeat('a', 256),
        ])->assertUnprocessable()->assertJsonValidationErrors(['assignee_name', 'reporter_name']);
    });

    it('lists the assignee name and counts it as assigned', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        namedIssue($project, $owner, assigneeName: 'Freelance Fred');
        namedIssue($project, $owner);

        $this->actingAs($owner, 'sanctum')->getJson('/api/issues?project=THI')
            ->assertOk()
            ->assertJsonFragment(['identifier' => 'THI-1', 'assignee' => null, 'assignee_name' => 'Freelance Fred']);

        $this->actingAs($owner, 'sanctum')->getJson('/api/issues?project=THI&assignee=none')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.identifier', 'THI-2');
    });

    it('shows both names on a single issue', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred', reporterName: 'Client Carla');

        $this->actingAs($owner, 'sanctum')->getJson("/api/issues/{$issue->identifier}")
            ->assertOk()
            ->assertJson([
                'owner' => $owner->email,
                'reporter_name' => 'Client Carla',
                'assignee' => null,
                'assignee_name' => 'Freelance Fred',
            ]);
    });
});

describe('the pages', function () {
    it('sends the names to the board, the list and the ticket', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $issue = namedIssue($project, $owner, assigneeName: 'Freelance Fred', reporterName: 'Client Carla');

        foreach (['/issues/board', '/issues'] as $url) {
            $this->actingAs($owner)->get($url)
                ->assertInertia(fn ($page) => $page
                    ->where('issues.0.assignee', null)
                    ->where('issues.0.assigneeName', 'Freelance Fred')
                    ->where('issues.0.reporterName', 'Client Carla')
                );
        }

        $this->actingAs($owner)->get("/issues/{$issue->identifier}")
            ->assertInertia(fn ($page) => $page
                ->where('issue.assignee', null)
                ->where('issue.assigneeName', 'Freelance Fred')
                ->where('issue.reporterName', 'Client Carla')
                ->where('issue.owner.id', $owner->id)
            );
    });

    it('lists who an issue can be assigned to', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $viewer = User::factory()->create(['name' => 'Bea']);
        joinProjects($viewer, $project, ProjectLevel::Read);
        $dev = User::factory()->create(['name' => 'Ann']);
        joinProjects($dev, $project, ProjectLevel::Write);

        $this->actingAs($viewer)->getJson("/projects/{$project->key}/members/options")
            ->assertOk()
            ->assertExactJson([
                ['id' => $dev->id, 'name' => 'Ann', 'email' => $dev->email],
                ['id' => $viewer->id, 'name' => 'Bea', 'email' => $viewer->email],
            ]);
    });

    it('keeps the member list from non-members', function () {
        $project = Project::factory()->create(['key' => 'THI']);

        $this->actingAs(User::factory()->create())->getJson("/projects/{$project->key}/members/options")
            ->assertForbidden();
    });
});

describe('bulk changes', function () {
    it('drops a typed-in name when assigning or unassigning in bulk', function () {
        $project = Project::factory()->create(['key' => 'THI']);
        $owner = member($project);
        $named = namedIssue($project, $owner, assigneeName: 'Freelance Fred');
        $other = namedIssue($project, $owner, assigneeName: 'Freelance Fred');

        $action = app(BulkUpdateIssuesAction::class);
        $action->handle([$named->identifier], ['assignee_id' => $owner->id], $owner);
        $action->handle([$other->identifier], ['assignee_id' => null], $owner);

        expect($named->refresh()->assignee_id)->toBe($owner->id)
            ->and($named->assignee_name)->toBeNull()
            ->and($other->refresh()->assignee_id)->toBeNull()
            ->and($other->assignee_name)->toBeNull();
    });
});
