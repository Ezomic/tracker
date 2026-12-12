<?php

declare(strict_types=1);

use App\Actions\PullAzureBoardsAction;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use Tests\Fakes\FakeAzureBoards;

beforeEach(function () {
    $this->azure = FakeAzureBoards::serve(new FakeAzureBoards);
    $this->project = Project::factory()->create(['key' => 'PB']);
    AzureSync::factory()->for($this->project)->create(['push_enabled' => true]);
});

function syncedIssue(Project $project, int $id): Issue
{
    app(PullAzureBoardsAction::class)->handle($project);

    return Issue::query()->where('project_id', $project->id)->where('external_ref', (string) $id)->sole();
}

it('only lists what it would change without --apply', function () {
    $this->azure->add(1, 'Epic', ['type' => 'Epic'])->add(2, 'Fix', ['parent' => 1]);
    $issue = syncedIssue($this->project, 2);

    $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => [$issue->identifier]])
        ->expectsOutput("{$issue->identifier}: would change AB#2 from Task to Issue")
        ->assertSuccessful();

    expect($this->azure->items[2]['type'])->toBe('Task')
        ->and($this->azure->writes)->toBe([]);
});

it('turns a Task under an Epic into an Issue, keeping its state and parent, and stays in sync', function () {
    $this->azure->add(1, 'Epic', ['type' => 'Epic'])->add(2, 'Fix', ['parent' => 1, 'state' => 'Doing']);
    $issue = syncedIssue($this->project, 2);

    $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => [$issue->identifier], '--apply' => true])
        ->expectsOutput("{$issue->identifier}: changed AB#2 from Task to Issue")
        ->assertSuccessful();

    expect($this->azure->items[2]['type'])->toBe('Issue')
        ->and($this->azure->items[2]['state'])->toBe('Doing')
        ->and($this->azure->items[2]['parent'])->toBe(1)
        ->and($issue->refresh()->azure_rev)->toBe($this->azure->items[2]['rev']);

    // The next pull finds nothing new to take over or send back.
    $writes = count($this->azure->writes);
    $sync = app(PullAzureBoardsAction::class)->handle($this->project);
    expect($sync?->updated_count)->toBe(0)
        ->and($this->azure->writes)->toHaveCount($writes);
});

it('turns a Task without a parent into an Issue', function () {
    $this->azure->add(2, 'Los');
    $issue = syncedIssue($this->project, 2);

    $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => [$issue->identifier], '--apply' => true])->assertSuccessful();

    expect($this->azure->items[2]['type'])->toBe('Issue');
});

it('leaves a Task under an Issue, an Issue, a parent and unknown issues alone', function () {
    $this->azure
        ->add(1, 'Kaart', ['type' => 'Issue'])
        ->add(2, 'Taak', ['parent' => 1])
        ->add(3, 'Al een issue', ['type' => 'Issue']);
    $underIssue = syncedIssue($this->project, 2);
    $issue = syncedIssue($this->project, 3);
    $parent = Issue::factory()->for($this->project)->create(['source' => AzureSync::SOURCE, 'external_ref' => '9']);
    Issue::factory()->for($this->project)->create(['parent_id' => $parent->id, 'source' => 'other']);
    $writes = count($this->azure->writes);

    $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => [$underIssue->identifier, $issue->identifier, $parent->identifier, 'PB-999'], '--apply' => true])
        ->expectsOutput("{$underIssue->identifier}: skipped: a Task under an Issue, which the board shows")
        ->expectsOutput("{$issue->identifier}: skipped: already a Issue")
        ->expectsOutput("{$parent->identifier}: skipped: has children")
        ->expectsOutput('PB-999: skipped: not a synced issue of this project')
        ->assertSuccessful();

    expect($this->azure->writes)->toHaveCount($writes)
        ->and($this->azure->items[2]['type'])->toBe('Task');
});

it('reports an item that is gone from Azure', function () {
    $this->azure->add(2, 'Weg');
    $issue = syncedIssue($this->project, 2);
    $this->azure->delete(2);

    $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => [$issue->identifier]])
        ->expectsOutput("{$issue->identifier}: skipped: not found in Azure")
        ->assertSuccessful();
});

it('refuses while a sync run holds the lock, or when pushing is off', function () {
    $lock = Cache::lock(PullAzureBoardsAction::lockName($this->project->id), 60);
    $lock->get();

    expect(fn () => $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => ['PB-1']])->run())
        ->toThrow(RuntimeException::class, 'A sync run holds the lock');

    $lock->release();
    $this->project->azureSync->update(['push_enabled' => false]);

    expect(fn () => $this->artisan('azure:tasks-to-issues', ['project' => 'PB', 'issues' => ['PB-1']])->run())
        ->toThrow(RuntimeException::class, 'Pushing to Azure is not on for PB.');
});
