<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Mail\OrganizationInvitationMail;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

it('lets an organization owner invite someone new from the project page, as a guest who sees that project', function () {
    Mail::fake();
    [$org, $owner] = organizationWith();
    $project = Project::factory()->create(['key' => 'CAS', 'organization_id' => $org->id]);
    joinProjects($owner, $project, ProjectLevel::Admin);

    $this->actingAs($owner)->get('/projects/CAS/members')
        ->assertInertia(fn ($page) => $page->where('canInvite', true)->has('assignable', 0));

    $this->actingAs($owner)->post('/projects/CAS/invitations', ['email' => 'New@Example.com', 'level' => 'write'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $invitation = Invitation::query()->sole();
    expect($invitation->only(['organization_id', 'email', 'project_id']))->toBe(['organization_id' => $org->id, 'email' => 'new@example.com', 'project_id' => $project->id])
        ->and($invitation->role)->toBe(OrganizationRole::Guest)
        ->and($invitation->level)->toBe(ProjectLevel::Write);
    Mail::assertQueued(OrganizationInvitationMail::class, fn ($mail) => $mail->hasTo('new@example.com'));
});

it('adds someone already in the organization straight away instead of inviting them', function () {
    Mail::fake();
    [$org, $owner] = organizationWith();
    $project = Project::factory()->create(['key' => 'CAS', 'organization_id' => $org->id]);
    joinProjects($owner, $project, ProjectLevel::Admin);
    $colleague = User::factory()->create(['email' => 'colleague@example.com']);
    $org->members()->attach($colleague->id, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($owner)->post('/projects/CAS/invitations', ['email' => 'colleague@example.com', 'level' => 'read'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($project->grantFor($colleague))->toBe(ProjectLevel::Read)
        ->and(Invitation::query()->count())->toBe(0);
    Mail::assertNothingQueued();
});

it('refuses someone who already has access to the project', function () {
    [$org, $owner] = organizationWith();
    $project = Project::factory()->create(['key' => 'CAS', 'organization_id' => $org->id]);
    joinProjects($owner, $project, ProjectLevel::Admin);

    $this->actingAs($owner)->post('/projects/CAS/invitations', ['email' => $owner->email, 'level' => 'read'])
        ->assertSessionHasErrors('email');
});

it('leaves inviting new people to whoever manages the organization, even for a project admin', function () {
    Mail::fake();
    [$org, $plain] = organizationWith(OrganizationRole::Member);
    $project = Project::factory()->create(['key' => 'CAS', 'organization_id' => $org->id]);
    joinProjects($plain, $project, ProjectLevel::Admin);

    $this->actingAs($plain)->get('/projects/CAS/members')
        ->assertInertia(fn ($page) => $page->where('canManage', true)->where('canInvite', false));
    $this->actingAs($plain)->post('/projects/CAS/invitations', ['email' => 'new@example.com', 'level' => 'write'])
        ->assertForbidden();

    $writer = member($project, ProjectLevel::Write);
    $this->actingAs($writer)->post('/projects/CAS/invitations', ['email' => 'new@example.com', 'level' => 'write'])
        ->assertForbidden();
    Mail::assertNothingQueued();
});

it('validates the email address and the level', function (array $data, string $field) {
    [$org, $owner] = organizationWith();
    $project = Project::factory()->create(['key' => 'CAS', 'organization_id' => $org->id]);
    joinProjects($owner, $project, ProjectLevel::Admin);

    $this->actingAs($owner)->post('/projects/CAS/invitations', $data)->assertSessionHasErrors($field);
})->with([
    [['email' => 'not-an-email', 'level' => 'write'], 'email'],
    [['email' => 'a@example.com', 'level' => 'owner'], 'level'],
]);
