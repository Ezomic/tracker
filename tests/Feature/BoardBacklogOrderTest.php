<?php

declare(strict_types=1);

use App\Actions\StartStartableAgentRunsAction;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Support\BacklogOrder;
use App\Support\RelatedTickets;
use Illuminate\Support\Facades\DB;

/**
 * A ticket at a given board position. `score` null with `checked` false is
 * a ticket never checked; `blocked` links it to an open ticket elsewhere.
 *
 * @param  array{status?: IssueStatus, checked?: bool, canStart?: bool, score?: int|null, blocked?: bool, priority?: IssuePriority}  $state
 */
function backlogTicket(Project $project, string $identifier, int $position, array $state = []): Issue
{
    $issue = Issue::factory()->for($project)->create([
        'identifier' => $identifier,
        'number' => (int) substr($identifier, strrpos($identifier, '-') + 1),
        'status' => $state['status'] ?? IssueStatus::Backlog,
        'priority' => $state['priority'] ?? IssuePriority::None,
    ]);
    DB::table('issues')->where('id', $issue->id)->update(['board_position' => $position]);
    $issue->refresh();

    if ($state['checked'] ?? true) {
        $canStart = $state['canStart'] ?? true;
        $issue->forceFill(['readiness' => [
            'ready' => $canStart, 'can_start' => $canStart, 'score' => $state['score'] ?? 80,
            'summary' => 'Checked.', 'missing' => [], 'questions' => [],
            'fingerprint' => $issue->readinessFingerprint(), 'related' => RelatedTickets::fingerprint($issue),
            'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
        ]])->saveQuietly();
    }

    if ($state['blocked'] ?? false) {
        $blocker = Issue::factory()->for($project)->create(['status' => IssueStatus::InProgress]);
        $issue->links()->create(['related_issue_id' => $blocker->id, 'relation' => 'blocked_by']);
    }

    return $issue;
}

/**
 * The identifiers of one lane (status) of the project's board, top to bottom.
 *
 * @return list<string>
 */
function boardLane(Project $project, IssueStatus $status, ?Closure $as = null): array
{
    $issues = [];
    test()->actingAs(member($project))
        ->get("/{$project->key}/board")
        ->assertInertia(function ($page) use (&$issues) {
            $issues = $page->toArray()['props']['issues'];
        });

    return array_values(array_map(
        fn (array $issue) => $as ? $as($issue) : $issue['identifier'],
        array_filter($issues, fn (array $issue) => $issue['status'] === $status->value),
    ));
}

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'ORD']);
});

it('puts what can start first, then what is not ready, then what waits on another ticket', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['blocked' => true, 'score' => 95]);
    backlogTicket($this->project, 'ORD-2', 2000, ['canStart' => false, 'score' => 90]);
    backlogTicket($this->project, 'ORD-3', 3000, ['score' => 40]);

    expect(boardLane($this->project, IssueStatus::Backlog))->toBe(['ORD-3', 'ORD-2', 'ORD-1'])
        ->and(boardLane($this->project, IssueStatus::Backlog, fn (array $issue) => $issue['backlogGroup']))->toBe([0, 1, 2]);
});

it('counts a blocked ticket as waiting even when its check says it can start', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['blocked' => true, 'canStart' => true, 'score' => 100]);
    backlogTicket($this->project, 'ORD-2', 2000, ['checked' => false]);

    expect(boardLane($this->project, IssueStatus::Backlog))->toBe(['ORD-2', 'ORD-1']);
});

it('sorts each group by readiness, highest first', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['score' => 40]);
    backlogTicket($this->project, 'ORD-2', 2000, ['score' => 90]);
    backlogTicket($this->project, 'ORD-3', 3000, ['score' => 70]);
    backlogTicket($this->project, 'ORD-4', 4000, ['canStart' => false, 'score' => 20]);
    backlogTicket($this->project, 'ORD-5', 5000, ['canStart' => false, 'score' => 60]);
    backlogTicket($this->project, 'ORD-6', 6000, ['blocked' => true, 'score' => 10]);
    backlogTicket($this->project, 'ORD-7', 7000, ['blocked' => true, 'score' => 50]);

    expect(boardLane($this->project, IssueStatus::Backlog))
        ->toBe(['ORD-2', 'ORD-3', 'ORD-1', 'ORD-5', 'ORD-4', 'ORD-7', 'ORD-6']);
});

it('puts tickets never checked last in their group, below a score of 0', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['checked' => false]);
    backlogTicket($this->project, 'ORD-2', 2000, ['canStart' => false, 'score' => 0]);
    backlogTicket($this->project, 'ORD-3', 3000, ['checked' => false, 'blocked' => true]);
    backlogTicket($this->project, 'ORD-4', 4000, ['blocked' => true, 'score' => 30]);

    expect(boardLane($this->project, IssueStatus::Backlog))->toBe(['ORD-2', 'ORD-1', 'ORD-4', 'ORD-3']);
});

it('keeps the board position, then the newest, between equal groups and scores', function () {
    backlogTicket($this->project, 'ORD-1', 3000, ['score' => 70]);
    backlogTicket($this->project, 'ORD-2', 1000, ['score' => 70]);
    backlogTicket($this->project, 'ORD-3', 2000, ['score' => 70]);
    $this->travel(1)->minutes();
    backlogTicket($this->project, 'ORD-4', 2000, ['score' => 70]);

    expect(boardLane($this->project, IssueStatus::Backlog))->toBe(['ORD-2', 'ORD-4', 'ORD-3', 'ORD-1']);
});

it('leaves the other lanes in board order', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['status' => IssueStatus::InProgress, 'blocked' => true, 'score' => 90]);
    backlogTicket($this->project, 'ORD-2', 2000, ['status' => IssueStatus::InProgress, 'checked' => false]);
    backlogTicket($this->project, 'ORD-3', 3000, ['status' => IssueStatus::InProgress, 'score' => 50]);
    backlogTicket($this->project, 'ORD-4', 1000, ['status' => IssueStatus::InReview, 'score' => 10]);
    backlogTicket($this->project, 'ORD-5', 2000, ['status' => IssueStatus::InReview, 'score' => 99]);

    // The blockers made for ORD-1 sit in this lane too, at position 0.
    expect(array_values(array_filter(
        boardLane($this->project, IssueStatus::InProgress),
        fn (string $identifier) => in_array($identifier, ['ORD-1', 'ORD-2', 'ORD-3'], true),
    )))->toBe(['ORD-1', 'ORD-2', 'ORD-3'])
        ->and(boardLane($this->project, IssueStatus::InReview))->toBe(['ORD-4', 'ORD-5'])
        ->and(boardLane($this->project, IssueStatus::InReview, fn (array $issue) => $issue['backlogGroup']))->toBe([null, null]);
});

it('lists what Claude can start in the order of the lane', function () {
    backlogTicket($this->project, 'ORD-1', 1000, ['score' => 40]);
    backlogTicket($this->project, 'ORD-2', 2000, ['blocked' => true, 'score' => 100]);
    backlogTicket($this->project, 'ORD-3', 3000, ['score' => 90]);
    backlogTicket($this->project, 'ORD-4', 4000, ['canStart' => false, 'score' => 95]);
    backlogTicket($this->project, 'ORD-5', 500, ['score' => 90]);

    $startable = app(StartStartableAgentRunsAction::class)->startable($this->project)->pluck('identifier')->all();

    expect($startable)->toBe(['ORD-5', 'ORD-3', 'ORD-1'])
        ->and(array_slice(boardLane($this->project, IssueStatus::Backlog), 0, 3))->toBe($startable);
});

it('starts by itself in the order of the lane, the most urgent first', function () {
    [$user, $project] = agentProject();
    $project->forceFill(['agent_auto_start' => true, 'agent_auto_start_by' => $user->id, 'agent_max_running' => 5])->save();
    backlogTicket($project, 'AGT-11', 1000, ['score' => 40]);
    backlogTicket($project, 'AGT-12', 2000, ['blocked' => true, 'score' => 100]);
    backlogTicket($project, 'AGT-13', 3000, ['score' => 90]);
    backlogTicket($project, 'AGT-14', 4000, ['score' => 30, 'priority' => IssuePriority::Urgent]);
    backlogTicket($project, 'AGT-15', 500, ['score' => 90]);
    fakeGitHubActions();

    $this->artisan('agents:start-ready')->assertSuccessful();

    $started = Issue::query()->where('project_id', $project->id)
        ->whereHas('activities', fn ($query) => $query->where('type', 'agent_started'))
        ->get()
        ->sortBy(fn (Issue $issue): int => $issue->activities()->where('type', 'agent_started')->min('id'))
        ->pluck('identifier')->values()->all();

    // Urgent jumps the queue; the rest go top to bottom as the lane shows them.
    expect($started)->toBe(['AGT-14', 'AGT-15', 'AGT-13', 'AGT-11']);
});

it('never counts an archived ticket, one outside the backlog, or an epic as startable', function () {
    $archived = backlogTicket($this->project, 'ORD-1', 1000);
    $archived->forceFill(['archived_at' => now()])->saveQuietly();
    $doing = backlogTicket($this->project, 'ORD-2', 2000, ['status' => IssueStatus::InProgress]);
    $epic = backlogTicket($this->project, 'ORD-3', 3000);
    Issue::factory()->for($this->project)->create(['parent_id' => $epic->id, 'status' => IssueStatus::Done]);
    $plain = backlogTicket($this->project, 'ORD-4', 4000);

    expect(BacklogOrder::startable($archived))->toBeFalse()
        ->and(BacklogOrder::group($archived))->toBe(BacklogOrder::NOT_READY)
        ->and(BacklogOrder::startable($doing))->toBeFalse()
        ->and(BacklogOrder::startable($epic->fresh()))->toBeFalse()
        ->and(BacklogOrder::startable(Issue::query()->withCount('children')->findOrFail($epic->id)))->toBeFalse()
        ->and(BacklogOrder::startable(Issue::query()->withCount('children')->findOrFail($plain->id)))->toBeTrue()
        ->and(BacklogOrder::startable($plain->fresh()))->toBeTrue();
});

it('shows an archived backlog ticket below the ones that can start', function () {
    $archived = backlogTicket($this->project, 'ORD-1', 1000, ['score' => 100]);
    $archived->forceFill(['archived_at' => now()])->saveQuietly();
    backlogTicket($this->project, 'ORD-2', 2000, ['score' => 10]);

    $lane = [];
    $this->actingAs(member($this->project))
        ->get('/ORD/board?archived=1')
        ->assertInertia(function ($page) use (&$lane) {
            $lane = array_column($page->toArray()['props']['issues'], 'identifier');
        });

    expect($lane)->toBe(['ORD-2', 'ORD-1']);
});
