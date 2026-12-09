<?php

declare(strict_types=1);

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Carbon\CarbonImmutable;

/**
 * @return list<string> identifiers of the done cards, newest close first
 */
function closeIssues(Project $project, int $count): array
{
    $start = CarbonImmutable::parse('2026-01-01');

    return collect(range(1, $count))
        ->map(fn (int $day): string => Issue::factory()->for($project)->create([
            'status' => IssueStatus::Done,
            'closed_at' => $start->addDays($day),
        ])->identifier)
        ->reverse()
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function boardDone(mixed $issues): array
{
    return collect($issues)
        ->where('status', IssueStatus::Done->value)
        ->pluck('identifier')
        ->sort()
        ->values()
        ->all();
}

it('ships only the 50 most recently closed done cards', function (string $url) {
    $project = Project::factory()->create(['key' => 'THI']);
    $done = closeIssues($project, 53);
    $open = Issue::factory()->for($project)->create(['status' => IssueStatus::Backlog]);

    $this->actingAs(member($project))
        ->get($url)
        ->assertInertia(fn ($page) => $page
            ->where('olderDone', 3)
            ->where('issues', fn ($issues) => boardDone($issues) === collect($done)->take(50)->sort()->values()->all()
                && collect($issues)->contains('identifier', $open->identifier)));
})->with(['all projects' => '/issues/board', 'project' => '/THI/board']);

it('ships every done card on request', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    $done = closeIssues($project, 52);

    $this->actingAs(member($project))
        ->get('/THI/board?done=all')
        ->assertInertia(fn ($page) => $page
            ->where('olderDone', 0)
            ->where('issues', fn ($issues) => boardDone($issues) === collect($done)->sort()->values()->all()));
});

it('has nothing older when done fits under the cap', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    closeIssues($project, 50);

    $this->actingAs(member($project))
        ->get('/THI/board')
        ->assertInertia(fn ($page) => $page
            ->where('olderDone', 0)
            ->where('issues', fn ($issues) => count(boardDone($issues)) === 50));
});

it('caps a project board by its own done cards only', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    $other = Project::factory()->create(['key' => 'OTH']);
    $mine = closeIssues($project, 3);
    closeIssues($other, 60);
    $user = member($project);
    joinProjects($user, $other);

    $this->actingAs($user)
        ->get('/THI/board')
        ->assertInertia(fn ($page) => $page
            ->where('olderDone', 0)
            ->where('issues', fn ($issues) => boardDone($issues) === collect($mine)->sort()->values()->all()));
});

it('puts done cards without a close date behind closed ones', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    closeIssues($project, 50);
    $canceled = Issue::factory()->for($project)->create(['status' => IssueStatus::Done, 'closed_at' => null]);

    $this->actingAs(member($project))
        ->get('/THI/board')
        ->assertInertia(fn ($page) => $page
            ->where('olderDone', 1)
            ->where('issues', fn ($issues) => ! collect($issues)->contains('identifier', $canceled->identifier)));
});

it('marks a parent past the cap as off the board', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    $epic = Issue::factory()->for($project)->create([
        'status' => IssueStatus::Done,
        'closed_at' => CarbonImmutable::parse('2025-01-01'),
    ]);
    closeIssues($project, 50);
    $child = Issue::factory()->for($project)->create(['status' => IssueStatus::Backlog, 'parent_id' => $epic->id]);

    $this->actingAs(member($project))
        ->get('/THI/board')
        ->assertInertia(fn ($page) => $page->where('issues', fn ($issues) => collect($issues)
            ->firstWhere('identifier', $child->identifier)['parent'] === ['offBoard' => true]));
});
