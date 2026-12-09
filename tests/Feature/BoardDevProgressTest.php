<?php

declare(strict_types=1);

use App\Enums\IssueStatus;
use App\Models\Commit;
use App\Models\Issue;
use App\Models\Project;
use App\Support\DevProgress;

it('measures an in-progress ticket by how far development got', function (int $commits, ?string $pullRequest, int $percent) {
    expect(DevProgress::percent(IssueStatus::InProgress, $commits, $pullRequest))->toBe($percent);
})->with([
    'started' => [0, null, 10],
    'one commit' => [1, null, 40],
    'several commits' => [5, null, 40],
    'pull request without commits' => [0, 'https://github.com/o/r/pull/1', 70],
    'pull request with commits' => [3, 'https://github.com/o/r/pull/1', 70],
]);

it('has no development progress outside In Progress', function (IssueStatus $status) {
    expect(DevProgress::percent($status, 3, 'https://github.com/o/r/pull/1'))->toBeNull();
})->with([IssueStatus::Backlog, IssueStatus::InReview, IssueStatus::Done]);

it('sends the development progress of in-progress cards to the board', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    $started = Issue::factory()->for($project)->create(['status' => IssueStatus::InProgress]);
    $committed = Issue::factory()->for($project)->create(['status' => IssueStatus::InProgress]);
    Commit::factory()->for($committed)->count(2)->create();
    $backlog = Issue::factory()->for($project)->create(['status' => IssueStatus::Backlog]);

    $this->actingAs(member($project))
        ->get('/issues/board')
        ->assertInertia(fn ($page) => $page->where('issues', fn ($issues) => collect($issues)
            ->pluck('devProgress', 'identifier')
            ->sortKeys()
            ->all() === collect([
                $started->identifier => 10,
                $committed->identifier => 40,
                $backlog->identifier => null,
            ])->sortKeys()->all()));
});

it('leaves development progress out where commits are not counted', function () {
    $project = Project::factory()->create(['key' => 'THI']);
    Issue::factory()->for($project)->create(['status' => IssueStatus::InProgress]);

    $this->actingAs(member($project))
        ->get('/issues')
        ->assertInertia(fn ($page) => $page->where('issues.0.devProgress', null));
});
