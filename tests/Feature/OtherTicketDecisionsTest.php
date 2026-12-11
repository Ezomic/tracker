<?php

declare(strict_types=1);

use App\Actions\CheckIssueReadinessAction;
use App\Actions\DraftAgentContextAction;
use App\Actions\ImproveIssueAction;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\Issue;
use App\Models\Project;
use App\Services\AgentContext\AgentContextDrafter;
use App\Services\Improving\TicketImprover;
use App\Services\Readiness\ReadinessChecker;
use App\Support\OtherTicketDecisions;
use Tests\Fakes\FakeAgentContextDrafter;
use Tests\Fakes\FakeReadinessChecker;
use Tests\Fakes\FakeTicketImprover;

/**
 * A project with a ticket under an epic.
 *
 * @return array{0: Project, 1: Issue, 2: Issue}
 */
function decisionsProject(): array
{
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $project = projectInOrganization($organization, $user, ['key' => 'PB']);
    $epic = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-1', 'title' => 'Portal', 'description' => 'The portal.']);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-66', 'title' => 'Branded mails', 'description' => 'A wordmark of 18px.', 'parent_id' => $epic->id]);

    return [$project, $issue, $epic];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function decidedTicket(Project $project, string $identifier, string $decisions, array $attributes = []): Issue
{
    return Issue::factory()->create([
        'project_id' => $project->id,
        'identifier' => $identifier,
        'title' => "Ticket {$identifier}",
        'description' => "Some text.\n\n## Beslissingen\n\n{$decisions}",
        ...$attributes,
    ]);
}

it('gives the decisions of other tickets in the project, with title and status', function () {
    [$project, $issue] = decisionsProject();
    decidedTicket($project, 'PB-48', '- Text 12/13/14/16/20/24/28/32px, radius 8/12/16/24px.', ['title' => 'Design tokens', 'status' => IssueStatus::Done]);

    expect(OtherTicketDecisions::section($issue))->toBe("## Decisions in other tickets of this project\n\n### PB-48 Design tokens (done)\n\n- Text 12/13/14/16/20/24/28/32px, radius 8/12/16/24px.");
});

it('leaves out the ticket itself, archived tickets, other projects and tickets without decisions', function () {
    [$project, $issue] = decisionsProject();
    $issue->forceFill(['description' => "## Decisions\n\n- Own decision."])->saveQuietly();
    decidedTicket($project, 'PB-2', '- Archived.', ['archived_at' => now()]);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-3', 'description' => 'Decisions are pending.']);
    Issue::factory()->create(['project_id' => $project->id, 'identifier' => 'PB-4', 'description' => "## Decisions\n\n"]);
    [$organization, $owner] = organizationWith(OrganizationRole::Owner);
    decidedTicket(projectInOrganization($organization, $owner, ['key' => 'XO']), 'XO-1', '- Foreign.');

    expect(OtherTicketDecisions::section($issue))->toBeNull();
});

it('puts linked or named tickets first, then the same epic, then the most recently changed', function () {
    [$project, $issue, $epic] = decisionsProject();
    decidedTicket($project, 'PB-10', '- Old.', ['updated_at' => now()->subDays(9)]);
    decidedTicket($project, 'PB-11', '- Recent.', ['updated_at' => now()->subDay()]);
    decidedTicket($project, 'PB-12', '- Sibling.', ['parent_id' => $epic->id, 'updated_at' => now()->subDays(5)]);
    decidedTicket($project, 'PB-13', '- Named.', ['updated_at' => now()->subDays(30)]);
    $issue->forceFill(['description' => 'Uses the PB-13 tokens.'])->saveQuietly();

    preg_match_all('/^### (PB-\d+)/m', (string) OtherTicketDecisions::section($issue), $order);

    expect($order[1])->toBe(['PB-13', 'PB-12', 'PB-11', 'PB-10']);
});

it('does not group tickets without an epic as if they shared one', function () {
    [$project, $issue, $epic] = decisionsProject();
    $issue->forceFill(['parent_id' => null])->saveQuietly();
    decidedTicket($project, 'PB-10', '- No epic.', ['updated_at' => now()->subDays(9)]);
    decidedTicket($project, 'PB-11', '- Under an epic.', ['parent_id' => $epic->id, 'updated_at' => now()->subDay()]);

    preg_match_all('/^### (PB-\d+)/m', (string) OtherTicketDecisions::section($issue->fresh()), $order);

    expect($order[1])->toBe(['PB-11', 'PB-10']);
});

it('keeps at most six tickets', function () {
    [$project, $issue] = decisionsProject();

    foreach (range(10, 17) as $number) {
        decidedTicket($project, "PB-{$number}", "- Decision {$number}.", ['updated_at' => now()->subDays(20 - $number)]);
    }

    preg_match_all('/^### (PB-\d+)/m', (string) OtherTicketDecisions::section($issue), $order);

    expect($order[1])->toBe(['PB-17', 'PB-16', 'PB-15', 'PB-14', 'PB-13', 'PB-12']);
});

it('reads only the decisions, up to the next heading of the same level, at any level and in English or Dutch', function () {
    expect(OtherTicketDecisions::decisions("# Goal\n\nX.\n\n### Decisions:\n\n- A.\n#### Detail\n- B.\n\n### Next\n\n- Not this."))->toBe("- A.\n#### Detail\n- B.")
        ->and(OtherTicketDecisions::decisions("## beslissingen\n- C.\n# Top\n- Not this."))->toBe('- C.')
        ->and(OtherTicketDecisions::decisions("## Decisions\n- D."))->toBe('- D.')
        ->and(OtherTicketDecisions::decisions("```\n## Decisions\n```\n- Not this.\n\n## Decisions\n\n- H.\n```sh\n# a comment\n## Not a heading\n```\n- I.\n\n## Next\n\n- Not this."))->toBe("- H.\n```sh\n# a comment\n## Not a heading\n```\n- I.")
        ->and(OtherTicketDecisions::decisions("Text.\r\n\r\n## Beslissingen\r\n\r\n- F.\r\n- G.\r\n\r\n## Next\r\n- Not this."))->toBe("- F.\n- G.")
        ->and(OtherTicketDecisions::decisions('Decisions are made below.'))->toBeNull()
        ->and(OtherTicketDecisions::decisions("## Decisions made\n- E."))->toBeNull();
});

it('cuts a long decisions section short', function () {
    $decisions = OtherTicketDecisions::decisions("## Decisions\n\n".str_repeat('é', 1300));

    expect($decisions)->toBe(str_repeat('é', 1200).' …')
        ->and(OtherTicketDecisions::decisions("## Decisions\n\n".str_repeat('a', 1200)))->toBe(str_repeat('a', 1200))
        ->and(OtherTicketDecisions::decisions("## Decisions\n\n".str_repeat('a', 1199).' '.str_repeat('b', 50)))->toBe(str_repeat('a', 1199).' …');
});

it('shows the readiness check the decisions of other tickets before the repositories', function () {
    [$project, $issue] = decisionsProject();
    $project->forceFill(['github_repos' => ['https://github.com/Ezomic/app', 'https://github.com/Ezomic/admin']])->save();
    decidedTicket($project, 'PB-48', '- Radius 8/12/16/24px.');
    $checker = new FakeReadinessChecker(['criteria' => readinessCriteria('met'), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);
    app()->instance(ReadinessChecker::class, $checker);

    app(CheckIssueReadinessAction::class)->handle($issue->fresh(), null);

    expect($checker->tickets[0])->toContain("\n\n## Decisions in other tickets of this project\n\n### PB-48 Ticket PB-48 (backlog)\n\n- Radius 8/12/16/24px.")
        ->and(strpos($checker->tickets[0], '## Decisions in other tickets'))->toBeLessThan(strpos($checker->tickets[0], '## Repositories') ?: PHP_INT_MAX);
});

it('shows the rewrite the decisions of other tickets', function () {
    [$project, $issue] = decisionsProject();
    decidedTicket($project, 'PB-48', '- Radius 8/12/16/24px.');
    $improver = new FakeTicketImprover('Better.');
    app()->instance(TicketImprover::class, $improver);

    app(ImproveIssueAction::class)->handle($issue->fresh());

    expect($improver->tickets[0])->toContain("A wordmark of 18px.\n\n## Parent epic: Portal\n\nThe portal.\n\n## Decisions in other tickets of this project\n\n### PB-48");
});

it('leaves the section out of the rewrite when no other ticket has decisions', function () {
    [, $issue] = decisionsProject();
    $improver = new FakeTicketImprover('Better.');
    app()->instance(TicketImprover::class, $improver);

    app(ImproveIssueAction::class)->handle($issue->fresh());

    expect($improver->tickets[0])->not->toContain('Decisions in other tickets');
});

it('shows the context drafter the decisions of other tickets, and drafts again when they change', function () {
    [$project, $issue] = decisionsProject();
    $other = decidedTicket($project, 'PB-48', '- Radius 8/12/16/24px.');
    $drafter = new FakeAgentContextDrafter('- Use 16px.');
    app()->instance(AgentContextDrafter::class, $drafter);

    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');
    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');
    $other->forceFill(['description' => "## Decisions\n\n- Radius 8/16px."])->saveQuietly();
    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');

    expect($drafter->tickets)->toHaveCount(2)
        ->and($drafter->tickets[0])->toContain("The portal.\n\n## Decisions in other tickets of this project\n\n### PB-48 Ticket PB-48 (backlog)\n\n- Radius 8/12/16/24px.\n\n## This run")
        ->and($drafter->tickets[1])->toContain('- Radius 8/16px.');
});

it('leaves the section out of the drafted context when no other ticket has decisions', function () {
    [, $issue] = decisionsProject();
    $drafter = new FakeAgentContextDrafter('');
    app()->instance(AgentContextDrafter::class, $drafter);

    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');

    expect($drafter->tickets[0])->not->toContain('Decisions in other tickets');
});

it('shows a re-check of an unchanged ticket both its previous check and the decisions of other tickets', function () {
    [$project, $issue] = decisionsProject();
    decidedTicket($project, 'PB-48', '- Text 12/13/14/16/20/24/28/32px.');
    $issue->forceFill(['readiness' => [
        'ready' => true, 'criteria' => readinessCriteria('met'), 'summary' => 'Clear.', 'missing' => [], 'questions' => [],
        'fingerprint' => $issue->readinessFingerprint(), 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $checker = new FakeReadinessChecker(['criteria' => readinessCriteria('met', ['consistency' => 'partial']), 'summary' => '18px is off the PB-48 scale.', 'missing' => ['18px wordmark against PB-48'], 'questions' => []]);
    app()->instance(ReadinessChecker::class, $checker);

    app(CheckIssueReadinessAction::class)->handle($issue->fresh(), null);

    expect($checker->tickets[0])->toContain("## Decisions in other tickets of this project\n\n### PB-48")
        ->toContain("## Previous check of this ticket\n- goal: met")
        ->toContain('- consistency: met')
        ->and($issue->fresh()->readiness['criteria']['consistency'])->toBe('partial');
});

it('puts decisions that hold design values before the same epic and recent ones, but after linked or named tickets', function () {
    [$project, $issue, $epic] = decisionsProject();
    decidedTicket($project, 'PB-48', '- Text 12/13/14/16/20/24/28/32px, radius 8/12/16/24px.', ['updated_at' => now()->subDays(30)]);
    decidedTicket($project, 'PB-50', '- Ink #011434.', ['updated_at' => now()->subDays(40)]);
    decidedTicket($project, 'PB-11', '- Recent.', ['updated_at' => now()->subDay()]);

    foreach (range(20, 25) as $number) {
        decidedTicket($project, "PB-{$number}", "- Sibling {$number}.", ['parent_id' => $epic->id, 'updated_at' => now()->subDays($number - 18)]);
    }

    decidedTicket($project, 'PB-13', '- Named.', ['updated_at' => now()->subDays(60)]);
    $issue->forceFill(['description' => 'Like PB-13.'])->saveQuietly();

    preg_match_all('/^### (PB-\d+)/m', (string) OtherTicketDecisions::section($issue->fresh()), $order);

    expect($order[1])->toBe(['PB-13', 'PB-48', 'PB-50', 'PB-20', 'PB-21', 'PB-22']);
});

it('tells design values from other numbers', function (string $decisions, bool $design) {
    expect(OtherTicketDecisions::holdsDesignValues($decisions))->toBe($design);
})->with([
    ['Heading 28px.', true],
    ['Spacing 1.5 rem.', true],
    ['Radius stays.', true],
    ['Radii 8 and 12.', true],
    ['Border #D9E5E1.', true],
    ['Text #fff.', true],
    ['Merged in #337.', false],
    ['See #12345.', false],
    ['Up to 20 items, 3 pixels of slack.', false],
    ['Use the app.css file.', false],
]);

it('quotes only tickets a member who sees only their own issues may see, when that member owns or is assigned this one', function () {
    [$project, $issue] = decisionsProject();
    $restricted = member($project, ProjectLevel::Write);
    $project->members()->updateExistingPivot($restricted->id, ['own_issues_only' => true]);
    $issue->forceFill(['assignee_id' => $restricted->id])->saveQuietly();
    decidedTicket($project, 'PB-48', '- Radius 8/12/16/24px.');
    $own = decidedTicket($project, 'PB-50', '- Their own.');
    $own->forceFill(['owner_id' => $restricted->id])->saveQuietly();
    decidedTicket($project, 'PB-51', '- Assigned to them.', ['assignee_id' => $restricted->id]);

    preg_match_all('/^### (PB-\d+)/m', (string) OtherTicketDecisions::section($issue->fresh()), $order);

    expect($order[1])->toBe(['PB-51', 'PB-50']);
});

it('quotes every ticket when the owner and assignee see the whole project', function () {
    [$project, $issue] = decisionsProject();
    $open = member($project, ProjectLevel::Write);
    $issue->forceFill(['assignee_id' => $open->id])->saveQuietly();
    decidedTicket($project, 'PB-48', '- Radius 8/12/16/24px.');

    expect(OtherTicketDecisions::section($issue->fresh()))->toContain('### PB-48');
});

it('serves the same run context when another ticket changes only in ways that reorder the decisions', function () {
    [$project, $issue] = decisionsProject();
    $older = decidedTicket($project, 'PB-10', '- Old.', ['updated_at' => now()->subDays(9)]);
    decidedTicket($project, 'PB-11', '- Recent.', ['updated_at' => now()->subDay()]);
    $drafter = new FakeAgentContextDrafter('- Go.');
    app()->instance(AgentContextDrafter::class, $drafter);

    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');
    $older->forceFill(['description' => "Other text.\n\n## Beslissingen\n\n- Old.", 'updated_at' => now()])->saveQuietly();
    app(DraftAgentContextAction::class)->handle($issue->fresh(), 'Ezomic/app');

    expect($drafter->tickets)->toHaveCount(1)
        ->and(strpos($drafter->tickets[0], '### PB-11'))->toBeLessThan(strpos($drafter->tickets[0], '### PB-10') ?: 0);
});
