<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Models\Issue;
use App\Models\Project;

function runTicket(): Issue
{
    $project = Project::factory()->create(['key' => 'RUN', 'github_repos' => ['acme/app', 'acme/admin']]);

    return (new CreateIssueAction)->handle($project, 'Build the export', IssueType::Feature);
}

function runAt(Issue $issue, string $time, string $type, array $data): void
{
    test()->travelTo($time);
    $issue->recordActivity($type, $data);
}

it('lists the dev agent runs on the ticket page, oldest first, with how each ended', function () {
    $issue = runTicket();
    runAt($issue, '2026-12-10 09:00:00', 'agent_started', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'repository' => 'acme/app', 'moved' => true]);
    runAt($issue, '2026-12-10 09:06:00', 'agent_finished', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'conclusion' => 'success']);
    runAt($issue, '2026-12-10 10:00:00', 'agent_started', ['url' => 'https://github.com/acme/admin/actions/runs/2', 'run_id' => 2, 'repository' => 'acme/admin', 'moved' => false]);
    runAt($issue, '2026-12-10 10:02:00', 'agent_finished', ['url' => 'https://github.com/acme/admin/actions/runs/2', 'run_id' => 2, 'conclusion' => 'failure']);
    runAt($issue, '2026-12-10 11:00:00', 'agent_started', ['url' => 'https://github.com/acme/admin/actions/runs/3', 'run_id' => 3, 'repository' => 'acme/admin', 'moved' => false]);
    runAt($issue, '2026-12-10 11:30:00', 'agent_started', ['url' => 'https://github.com/acme/app/actions/workflows/claude-ticket.yml']);

    $this->actingAs(member($issue->project))
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page->where('issue.agentRuns', [
            ['url' => 'https://github.com/acme/app/actions/runs/1', 'repository' => 'acme/app', 'startedAt' => '2026-12-10T09:00:00+00:00', 'state' => 'success', 'finishedAt' => '2026-12-10T09:06:00+00:00'],
            ['url' => 'https://github.com/acme/admin/actions/runs/2', 'repository' => 'acme/admin', 'startedAt' => '2026-12-10T10:00:00+00:00', 'state' => 'failure', 'finishedAt' => '2026-12-10T10:02:00+00:00'],
            ['url' => 'https://github.com/acme/admin/actions/runs/3', 'repository' => 'acme/admin', 'startedAt' => '2026-12-10T11:00:00+00:00', 'state' => 'running', 'finishedAt' => null],
            ['url' => 'https://github.com/acme/app/actions/workflows/claude-ticket.yml', 'repository' => null, 'startedAt' => '2026-12-10T11:30:00+00:00', 'state' => null, 'finishedAt' => null],
        ]));
});

it('matches a finished run by its id, not by its place on the timeline', function () {
    $issue = runTicket();
    runAt($issue, '2026-12-10 09:00:00', 'agent_started', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'repository' => 'acme/app']);
    runAt($issue, '2026-12-10 09:01:00', 'agent_started', ['url' => 'https://github.com/acme/admin/actions/runs/2', 'run_id' => 2, 'repository' => 'acme/admin']);
    runAt($issue, '2026-12-10 09:05:00', 'agent_finished', ['url' => 'https://github.com/acme/admin/actions/runs/2', 'run_id' => 2, 'conclusion' => 'cancelled']);

    $this->actingAs(member($issue->project))
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page
            ->where('issue.agentRuns.0.state', 'running')
            ->where('issue.agentRuns.1.state', 'cancelled'));
});

it('shows an empty list on a ticket that never had a run', function () {
    $issue = runTicket();

    $this->actingAs(member($issue->project))
        ->get("/issues/{$issue->identifier}")
        ->assertInertia(fn ($page) => $page->where('issue.agentRuns', []));
});

it('leaves runs off the board and the list', function (string $url) {
    $issue = runTicket();
    $issue->recordActivity('agent_started', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'repository' => 'acme/app']);

    $this->actingAs(member($issue->project))
        ->get($url)
        ->assertInertia(fn ($page) => $page->where('issues.0.agentRuns', null));
})->with(['board' => '/issues/board', 'list' => '/issues']);

it('sends the runs in the API', function () {
    $issue = runTicket();
    runAt($issue, '2026-12-10 09:00:00', 'agent_started', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'repository' => 'acme/app']);
    runAt($issue, '2026-12-10 09:04:00', 'agent_finished', ['url' => 'https://github.com/acme/app/actions/runs/1', 'run_id' => 1, 'conclusion' => 'success']);
    $issue->recordActivity('comment', ['body' => 'Not a run.']);

    $this->actingAs(member($issue->project), 'sanctum')
        ->getJson("/api/issues/{$issue->identifier}")
        ->assertOk()
        ->assertJsonPath('agent_runs', [
            ['url' => 'https://github.com/acme/app/actions/runs/1', 'repository' => 'acme/app', 'started_at' => '2026-12-10T09:00:00+00:00', 'state' => 'success', 'finished_at' => '2026-12-10T09:04:00+00:00'],
        ]);
});
