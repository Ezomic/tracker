<?php

declare(strict_types=1);

use App\Models\Issue;
use App\Models\Project;
use App\Models\SavedView;
use Inertia\Testing\AssertableInertia;

it('filters a project issue list by Azure board and lists the boards', function () {
    $project = Project::factory()->create();
    $user = member($project);
    Issue::factory()->for($project)->create(['title' => 'On control', 'azure_board' => 'Control center']);
    Issue::factory()->for($project)->create(['title' => 'On website', 'azure_board' => 'Website']);
    Issue::factory()->for($project)->create(['title' => 'Not synced']);

    $this->actingAs($user)->get("/{$project->key}/tickets?azure_board=Website")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('azureBoards', ['Control center', 'Website'])
            ->has('issues', 1)
            ->where('issues.0.title', 'On website')
            ->where('issues.0.azureBoard', 'Website')
            ->where('filters.azure_board', 'Website'));
});

it('lists no boards outside a project', function () {
    $project = Project::factory()->create();
    $user = member($project);
    Issue::factory()->for($project)->create(['azure_board' => 'Control center']);

    $this->actingAs($user)->get('/issues')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('azureBoards', []));
});

it('gives the board view the project boards', function () {
    $project = Project::factory()->create();
    $user = member($project);
    Issue::factory()->for($project)->create(['azure_board' => 'Control center']);

    $this->actingAs($user)->get("/{$project->key}/board")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('azureBoards', ['Control center']));
});

it('saves a view with a board filter', function () {
    $project = Project::factory()->create();
    $user = member($project);

    $this->actingAs($user)->post('/saved-views', [
        'name' => 'Control center',
        'project_id' => $project->id,
        'criteria' => ['azure_board' => 'Control center'],
    ])->assertSessionHasNoErrors();

    expect(SavedView::query()->where('user_id', $user->id)->sole()->criteria)->toBe(['azure_board' => 'Control center']);
});
