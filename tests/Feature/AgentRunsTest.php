<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Support\AgentRuns;
use Illuminate\Support\Carbon;

function activity(string $type, ?array $data, string $at = '2026-12-10 09:00:00'): Activity
{
    $activity = new Activity;
    $activity->type = $type;
    $activity->data = $data;
    $activity->created_at = Carbon::parse($at);

    return $activity;
}

it('reads a run that ended without a conclusion as finished', function () {
    $runs = AgentRuns::from([
        activity('agent_started', ['url' => 'https://example.test/runs/1', 'run_id' => 1, 'repository' => 'acme/app']),
        activity('agent_finished', ['run_id' => 1], '2026-12-10 09:05:00'),
    ]);

    expect($runs[0]['state'])->toBe('finished')
        ->and($runs[0]['finished_at']?->toIso8601String())->toBe('2026-12-10T09:05:00+00:00');
});

it('knows no repository or state for a run without an id', function () {
    $runs = AgentRuns::from([
        activity('agent_started', ['url' => 'https://example.test/workflow', 'repository' => 'acme/app']),
        activity('agent_finished', ['url' => 'https://example.test/workflow', 'conclusion' => 'success']),
    ]);

    expect($runs)->toHaveCount(1)
        ->and($runs[0]['repository'])->toBeNull()
        ->and($runs[0]['state'])->toBeNull()
        ->and($runs[0]['finished_at'])->toBeNull();
});

it('skips starts without a link, ids that are not numbers, and other activity', function () {
    $runs = AgentRuns::from([
        activity('agent_started', null),
        activity('agent_started', ['url' => 42, 'run_id' => 1]),
        activity('agent_started', ['url' => 'https://example.test/runs/2', 'run_id' => '2', 'repository' => 'acme/app']),
        activity('agent_finished', ['run_id' => '2', 'conclusion' => 'success']),
        activity('comment', ['url' => 'https://example.test/runs/3', 'run_id' => 3]),
    ]);

    expect($runs)->toHaveCount(1)
        ->and($runs[0]['url'])->toBe('https://example.test/runs/2')
        ->and($runs[0]['state'])->toBeNull()
        ->and($runs[0]['repository'])->toBeNull();
});

it('ignores a repository that is not text', function () {
    $runs = AgentRuns::from([activity('agent_started', ['url' => 'https://example.test/runs/1', 'run_id' => 1, 'repository' => 7])]);

    expect($runs[0]['repository'])->toBeNull()->and($runs[0]['state'])->toBe('running');
});
