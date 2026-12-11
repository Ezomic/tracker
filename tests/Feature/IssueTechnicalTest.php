<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Models\Issue;
use App\Support\TicketText;
use Inertia\Testing\AssertableInertia;

it('saves the technical part with the ticket and shows it', function () {
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'description' => 'What and why.']);

    $this->actingAs($user)->patch("/issues/{$issue->identifier}", [
        'title' => $issue->title, 'type' => $issue->type->value, 'priority' => $issue->priority->value,
        'description' => 'What and why.', 'technical' => 'Add a column.',
    ])->assertRedirect();

    expect($issue->refresh()->technical)->toBe('Add a column.')
        ->and($issue->activities()->where('type', 'technical_edited')->count())->toBe(1);
    $this->get("/issues/{$issue->identifier}")->assertInertia(fn (AssertableInertia $page) => $page->where('issue.technical', 'Add a column.'));
});

it('leaves the technical part alone when an update does not send it', function () {
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'technical' => 'Kept.']);

    $this->actingAs($user)->patch("/issues/{$issue->identifier}", [
        'title' => 'Renamed', 'type' => $issue->type->value, 'priority' => $issue->priority->value, 'description' => 'x',
    ])->assertRedirect();

    expect($issue->refresh()->technical)->toBe('Kept.');
});

it('gives Claude the technical part after the description, and only when there is one', function () {
    $issue = Issue::factory()->create(['title' => 'Export', 'description' => 'What and why.', 'technical' => 'Use dompdf.']);
    $plain = Issue::factory()->create(['title' => 'Export', 'description' => 'What and why.']);

    expect(TicketText::for($issue))->toStartWith("# {$issue->identifier} Export\n\nWhat and why.\n\n## Technical\n\nUse dompdf.")
        ->and(TicketText::for($plain))->not->toContain('## Technical');
});

it('makes a check outdated when the technical part changes, and keeps checks from before it current', function () {
    $issue = Issue::factory()->create(['description' => 'What and why.']);
    $before = $issue->readinessFingerprint();

    $issue->technical = '';
    expect($issue->readinessFingerprint())->toBe($before);

    $issue->technical = 'Use dompdf.';
    expect($issue->readinessFingerprint())->not->toBe($before);
});
