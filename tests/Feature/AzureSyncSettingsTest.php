<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\SyncAzureBoardsJob;
use App\Models\AzureSync;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeAzureBoards;

beforeEach(function () {
    $this->azure = FakeAzureBoards::serve(new FakeAzureBoards);
});

/**
 * @return array{0: Project, 1: User}
 */
function azureActor(OrganizationRole $role = OrganizationRole::Member, ?ProjectLevel $grant = ProjectLevel::Admin): array
{
    $organization = Organization::factory()->create();
    $project = Project::factory()->create(['organization_id' => $organization->id]);
    $user = User::factory()->create();
    $organization->members()->attach($user->id, ['role' => $role->value]);

    if ($grant !== null) {
        joinProjects($user, $project, $grant);
    }

    return [$project, $user];
}

function azureSettings(array $overrides = []): array
{
    return [
        'enabled' => true,
        'organization' => 'acme',
        'azure_project' => 'Product',
        'token' => 'azure-secret-token',
        'boards' => ['Control center'],
        'default_board' => 'Control center',
        ...$overrides,
    ];
}

describe('who may configure and trigger', function () {
    it('lets a project admin see, save and run', function (OrganizationRole $role, ?ProjectLevel $grant) {
        Queue::fake();
        [$project, $user] = azureActor($role, $grant);

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")->assertOk();
        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings())->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($user)->post("/projects/{$project->key}/azure-sync/run")->assertSessionHasNoErrors()->assertRedirect();

        Queue::assertPushed(SyncAzureBoardsJob::class);
    })->with([
        'project admin' => [OrganizationRole::Member, ProjectLevel::Admin],
        'organization owner' => [OrganizationRole::Owner, null],
        'organization admin' => [OrganizationRole::Admin, null],
    ]);

    it('forbids everyone else', function (OrganizationRole $role, ?ProjectLevel $grant) {
        Queue::fake();
        [$project, $user] = azureActor($role, $grant);
        AzureSync::factory()->for($project)->create();

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")->assertForbidden();
        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['organization' => 'evil']))->assertForbidden();
        $this->actingAs($user)->post("/projects/{$project->key}/azure-sync/run")->assertForbidden();

        expect($project->azureSync()->sole()->organization)->toBe('acme');
        Queue::assertNothingPushed();
    })->with([
        'writer' => [OrganizationRole::Member, ProjectLevel::Write],
        'reader' => [OrganizationRole::Member, ProjectLevel::Read],
        'member without a grant' => [OrganizationRole::Member, null],
        'guest even as project admin' => [OrganizationRole::Guest, ProjectLevel::Admin],
    ]);
});

describe('saving', function () {
    it('stores the settings with the board area', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings())->assertSessionHasNoErrors();

        $sync = $project->azureSync()->sole();
        expect($sync->enabled)->toBeTrue()
            ->and($sync->token)->toBe('azure-secret-token')
            ->and($sync->boards)->toBe([['team' => 'Control center', 'area' => 'Product\\Control center']])
            ->and($sync->default_board)->toBe('Control center');
    });

    it('keeps the stored token when none is sent', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['token' => '']))->assertSessionHasNoErrors();

        expect($project->azureSync()->sole()->token)->toBe('azure-secret-token');
    });

    it('needs a token the first time', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['token' => '']))->assertSessionHasErrors('token');

        expect($project->azureSync()->exists())->toBeFalse();
    });

    it('refuses a token Azure rejects', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['token' => 'wrong']))->assertSessionHasErrors('token');

        expect($project->azureSync()->exists())->toBeFalse();
    });

    it('refuses a project the token cannot see', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['azure_project' => 'Other']))->assertSessionHasErrors('azure_project');
    });

    it('refuses a board that spans other boards or does not exist', function (string $board) {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['boards' => [$board], 'default_board' => $board]))->assertSessionHasErrors('boards');
    })->with(['Talent App', 'Nowhere']);

    it('refuses names that could leave the Azure host', function (string $organization) {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['organization' => $organization]))->assertSessionHasErrors('organization');

        expect($this->azure->requests)->toBe([]);
    })->with(['evil.com/x', '../acme', 'acme@evil.com', '', ' ']);

    it('refuses two boards that show the same area', function () {
        [$project, $user] = azureActor();
        $this->azure->teams['Website'] = ['Product\\Control center'];

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['boards' => ['Control center', 'Website']]))->assertSessionHasErrors('boards');
    });

    it('accepts a first save without boards, since they are listed only after it', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['boards' => [], 'default_board' => null]))->assertSessionHasNoErrors();

        expect($project->azureSync()->sole()->boards)->toBe([]);
    });

    it('requires the default board to be a ticked one', function () {
        [$project, $user] = azureActor();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings(['default_board' => 'Website']))->assertSessionHasErrors('default_board');
    });

    it('switches off without asking for anything else, keeping the issues', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create();

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", ['enabled' => false])->assertSessionHasNoErrors();

        expect($project->azureSync()->sole()->enabled)->toBeFalse();
    });

    it('forgets the watermark when pointed at another project', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create(['azure_project' => 'Old', 'watermark' => now()]);

        $this->actingAs($user)->put("/projects/{$project->key}/azure-sync", azureSettings())->assertSessionHasNoErrors();

        expect($project->azureSync()->sole()->watermark)->toBeNull();
    });
});

describe('the page', function () {
    it('offers only boards that show one area, and never the token', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create();

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('projects/AzureSync')
                ->where('tokenSet', true)
                ->where('availableBoards', [
                    ['team' => 'Control center', 'area' => 'Product\\Control center'],
                    ['team' => 'Website', 'area' => 'Product\\Website'],
                ])
                ->where('settings.boards', ['Control center']));

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")->assertDontSee('azure-secret-token');
    });

    it('leaves out a board that also shows its child areas', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create();
        $this->azure->withChildren = ['Website'];

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('availableBoards', [
                ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ]));
    });

    it('shows why the boards could not be listed', function () {
        [$project, $user] = azureActor();
        AzureSync::factory()->for($project)->create();
        $this->azure->fail(401);

        $this->actingAs($user)->get("/projects/{$project->key}/azure-sync")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('availableBoards', [])->where('boardsError', 'token_rejected'));
    });

    it('refuses Sync now while sync is off', function () {
        Queue::fake();
        [$project, $user] = azureActor();

        $this->actingAs($user)->post("/projects/{$project->key}/azure-sync/run")->assertSessionHasErrors('sync');

        Queue::assertNothingPushed();
    });
});
