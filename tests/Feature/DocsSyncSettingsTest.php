<?php

declare(strict_types=1);

use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\SyncProjectDocsJob;
use App\Models\DocsSync;
use App\Models\Note;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeGitHub;

beforeEach(function () {
    config()->set('services.github.docs_token', 'secret-token-value');
    trustForDocsSync();
});

/**
 * @return array{0: Project, 1: User}
 */
function docsActor(OrganizationRole $role = OrganizationRole::Member, ?ProjectLevel $grant = ProjectLevel::Admin, ?Organization $organization = null): array
{
    $project = Project::factory()->create([
        'organization_id' => $organization->id ?? (int) config('services.github.docs_organization_id'),
        'github_repos' => ['acme/handbook', 'https://github.com/acme/other.git', 'https://gitlab.com/acme/elsewhere'],
    ]);
    $user = User::factory()->create();
    $project->organization?->members()->attach($user->id, ['role' => $role->value]);

    if ($grant !== null) {
        joinProjects($user, $project, $grant);
    }

    return [$project, $user];
}

function docsSettings(array $overrides = []): array
{
    return ['enabled' => true, 'repository' => 'acme/handbook', 'folder' => 'docs/', ...$overrides];
}

describe('who may configure and trigger', function () {
    it('lets a project admin see, save and run', function (OrganizationRole $role, ?ProjectLevel $grant) {
        Queue::fake();
        [$project, $user] = docsActor($role, $grant);

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")->assertOk();
        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings())->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasNoErrors()->assertRedirect();

        Queue::assertPushed(SyncProjectDocsJob::class);
    })->with([
        'project admin' => [OrganizationRole::Member, ProjectLevel::Admin],
        'organization owner' => [OrganizationRole::Owner, null],
        'organization admin' => [OrganizationRole::Admin, null],
    ]);

    it('forbids everyone else', function (OrganizationRole $role, ?ProjectLevel $grant) {
        Queue::fake();
        [$project, $user] = docsActor($role, $grant);
        DocsSync::factory()->for($project)->create(['folder' => 'docs/']);

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")->assertForbidden();
        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['folder' => 'secret/']))->assertForbidden();
        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertForbidden();

        expect($project->docsSync()->sole()->folder)->toBe('docs/');
        Queue::assertNothingPushed();
    })->with([
        'writer' => [OrganizationRole::Member, ProjectLevel::Write],
        'reader' => [OrganizationRole::Member, ProjectLevel::Read],
        'member without a grant' => [OrganizationRole::Member, null],
        'guest even as project admin' => [OrganizationRole::Guest, ProjectLevel::Admin],
    ]);

    it('forbids the admin of another organization', function () {
        [$project] = docsActor();
        [, $stranger] = docsActor(OrganizationRole::Owner, organization: Organization::factory()->create());

        $this->actingAs($stranger)->get("/projects/{$project->key}/docs-sync")->assertForbidden();
        $this->actingAs($stranger)->put("/projects/{$project->key}/docs-sync", docsSettings())->assertForbidden();
        $this->actingAs($stranger)->post("/projects/{$project->key}/docs-sync/run")->assertForbidden();

        expect(DocsSync::query()->count())->toBe(0);
    });

    it('sends signed-out visitors to log in', function () {
        [$project] = docsActor();

        $this->get("/projects/{$project->key}/docs-sync")->assertRedirect('/login');
        $this->put("/projects/{$project->key}/docs-sync", docsSettings())->assertRedirect('/login');
        $this->post("/projects/{$project->key}/docs-sync/run")->assertRedirect('/login');
    });
});

describe('settings page', function () {
    it('offers the linked GitHub repositories and defaults to docs/', function () {
        [$project, $user] = docsActor();

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page
                ->component('projects/DocsSync')
                ->where('configured', true)
                ->where('repositories', ['acme/handbook', 'acme/other'])
                ->where('settings', ['enabled' => false, 'repository' => 'acme/handbook', 'folder' => 'docs/'])
                ->where('pending', false)
                ->where('lastRun', null));
    });

    it('shows the last result and time without the token', function () {
        [$project, $user] = docsActor();
        $this->freezeSecond();
        DocsSync::factory()->for($project)->create([
            'status' => DocsSyncStatus::Partial,
            'finished_at' => now(),
            'succeeded_at' => now(),
            'imported_count' => 2,
            'skipped' => ['docs/a.md' => 'binary'],
        ]);

        $response = $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page
                ->where('lastRun.status', 'partial')
                ->where('lastRun.error', null)
                ->where('lastRun.finishedAt', now()->toIso8601String())
                ->where('lastRun.succeededAt', now()->toIso8601String())
                ->where('lastRun.imported', 2)
                ->where('lastRun.skipped', [['path' => 'docs/a.md', 'reason' => 'binary']]));

        expect($response->getContent())->not->toContain('secret-token-value');
    });

    it('says when no token is set, and refuses to run', function (?string $token) {
        Queue::fake();
        config()->set('services.github.docs_token', $token);
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create();

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('configured', false));
        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasErrors('sync');

        Queue::assertNothingPushed();
    })->with('blank');
});

describe('saving settings', function () {
    it('stores the folder with one trailing slash', function (string $given, string $stored) {
        [$project, $user] = docsActor();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['folder' => $given]))
            ->assertSessionHasNoErrors();

        expect($project->docsSync()->sole()->folder)->toBe($stored);
    })->with([
        ['docs', 'docs/'],
        ['docs/', 'docs/'],
        ['docs///', 'docs/'],
        ['  docs  ', 'docs/'],
        ['docs/architecture', 'docs/architecture/'],
        ['.github', '.github/'],
        ['docs..old', 'docs..old/'],
        ['Über docs/計画', 'Über docs/計画/'],
        [str_repeat('é', 200), str_repeat('é', 200).'/'],
    ]);

    it('rejects an unusable folder', function (mixed $folder) {
        [$project, $user] = docsActor();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['folder' => $folder]))
            ->assertSessionHasErrors('folder');

        expect(DocsSync::query()->count())->toBe(0);
    })->with([
        'missing' => [null],
        'empty' => [''],
        'blank' => ['   '],
        'root' => ['/'],
        'absolute' => ['/etc'],
        'dot' => ['.'],
        'parent' => ['..'],
        'traversal' => ['docs/../..'],
        'leading traversal' => ['../docs'],
        'dot segment' => ['docs/./a'],
        'empty segment' => ['docs//a'],
        'backslash' => ['docs\\..\\a'],
        'drive' => ['C:\\docs'],
        'control character' => ["docs\x07"],
        'newline inside' => ["do\ncs"],
        'nul byte' => ["docs\0x"],
        'invalid UTF-8' => ["docs\xE9x"],
        'too long' => [str_repeat('a', 201)],
        'array' => [['docs']],
        'number' => [12],
    ]);

    it('rejects a repository the project does not link', function (mixed $repository) {
        [$project, $user] = docsActor();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['repository' => $repository]))
            ->assertSessionHasErrors('repository');

        expect(DocsSync::query()->count())->toBe(0);
    })->with([
        'unlinked' => ['acme/secret'],
        'other host' => ['acme/elsewhere'],
        'url form' => ['https://github.com/acme/handbook'],
        'traversal' => ['acme/handbook/../secret'],
        'missing' => [null],
        'array' => [['acme/handbook']],
    ]);

    it('rejects a missing or odd switch', function (mixed $enabled) {
        [$project, $user] = docsActor();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['enabled' => $enabled]))
            ->assertSessionHasErrors('enabled');
    })->with([null, 'yes please', [[true]]]);

    it('starts over when the repository or folder changes, and not otherwise', function () {
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create(['head_sha' => str_repeat('a', 40), 'skipped' => ['docs/a.md' => 'binary'], 'folder_missing' => true]);

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings());

        expect($project->docsSync()->sole()->head_sha)->toBe(str_repeat('a', 40));

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['folder' => 'wiki']));

        expect($project->docsSync()->sole()->head_sha)->toBeNull()
            ->and($project->docsSync()->sole()->skipped)->toBeNull()
            ->and($project->docsSync()->sole()->folder_missing)->toBeFalse();

        $project->docsSync()->sole()->update(['head_sha' => str_repeat('b', 40)]);
        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", docsSettings(['folder' => 'wiki', 'repository' => 'acme/other']));

        expect($project->docsSync()->sole()->head_sha)->toBeNull()
            ->and(DocsSync::query()->count())->toBe(1);
    });

    it('archives the synced notes, and only those, when switched off', function () {
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create([
            'head_sha' => str_repeat('a', 40),
            'status' => DocsSyncStatus::Failed,
            'error' => DocsSyncError::Unexpected,
            'skipped' => ['docs/a.md' => 'binary'],
            'folder_missing' => true,
            'imported_count' => 3,
            'updated_count' => 2,
            'archived_count' => 1,
            'requested_at' => now(),
            'finished_at' => now(),
            'succeeded_at' => now(),
        ]);
        $synced = Note::factory()->for($project)->synced()->create();
        $manual = Note::factory()->for($project)->create();
        $elsewhere = Note::factory()->synced()->create();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", ['enabled' => false])
            ->assertSessionHasNoErrors();

        $sync = $project->docsSync()->sole();

        expect($sync->enabled)->toBeFalse()
            ->and($sync->head_sha)->toBeNull()
            ->and($sync->only(['status', 'error', 'skipped', 'requested_at', 'finished_at', 'succeeded_at']))
            ->each->toBeNull()
            ->and($sync->folder_missing)->toBeFalse()
            ->and($sync->only(['imported_count', 'updated_count', 'archived_count']))
            ->toBe(['imported_count' => 0, 'updated_count' => 0, 'archived_count' => 0])
            ->and($sync->repository)->toBe('acme/handbook')
            ->and($synced->fresh()->trashed())->toBeTrue()
            ->and($manual->fresh()->trashed())->toBeFalse()
            ->and($elsewhere->fresh()->trashed())->toBeFalse();
    });

    it('shows the stored repository, not another one, once it is unlinked', function (?array $linked) {
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create(['repository' => 'acme/handbook']);
        $project->update(['github_repos' => $linked]);

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('settings.repository', 'acme/handbook'));
    })->with(['another is linked' => [['acme/other']], 'none is linked' => [null]]);

    it('can be switched off after the repository was unlinked', function () {
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create();
        $project->update(['github_repos' => null]);

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", ['enabled' => false])
            ->assertSessionHasNoErrors();

        expect($project->docsSync()->sole()->enabled)->toBeFalse();
    });

    it('stores nothing when switched off before it was ever on', function () {
        [$project, $user] = docsActor();

        $this->actingAs($user)->put("/projects/{$project->key}/docs-sync", ['enabled' => false])
            ->assertSessionHasNoErrors();

        expect(DocsSync::query()->count())->toBe(0);
    });
});

describe('sync now', function () {
    it('queues a run and shows it as pending', function () {
        Queue::fake();
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create();

        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasNoErrors();

        Queue::assertPushed(SyncProjectDocsJob::class, fn (SyncProjectDocsJob $job): bool => $job->project->is($project));
        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('pending', true));

        $this->travel(11)->minutes();

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('pending', false));
    });

    it('does the same as the scheduled run', function () {
        $github = new FakeGitHub;
        $github->commit(['docs/a.md' => '# A']);
        FakeGitHub::serve([$github]);
        [$project, $user] = docsActor();
        DocsSync::factory()->for($project)->create();

        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run");

        expect($project->notes()->sole()->title)->toBe('A')
            ->and($project->docsSync()->sole()->status)->toBe(DocsSyncStatus::Succeeded);
    });

    it('refuses when sync is off or was never set up', function (bool $exists) {
        Queue::fake();
        [$project, $user] = docsActor();

        if ($exists) {
            DocsSync::factory()->for($project)->create(['enabled' => false]);
        }

        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasErrors('sync');

        Queue::assertNothingPushed();
    })->with([true, false]);
});

describe('synced notes are read-only', function () {
    it('refuses to edit or delete one, whoever asks', function (OrganizationRole $role, ?ProjectLevel $grant) {
        [$project, $user] = docsActor($role, $grant);
        $note = Note::factory()->for($project)->synced()->create(['title' => 'From repo', 'body' => 'original']);

        $this->actingAs($user)->patch("/{$project->key}/notes/{$note->id}", ['title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->actingAs($user)->delete("/{$project->key}/notes/{$note->id}")->assertForbidden();

        expect($note->fresh()->body)->toBe('original')
            ->and($note->fresh()->trashed())->toBeFalse();
    })->with([
        'writer' => [OrganizationRole::Member, ProjectLevel::Write],
        'project admin' => [OrganizationRole::Member, ProjectLevel::Admin],
        'organization owner' => [OrganizationRole::Owner, null],
    ]);

    it('stays read-only when a request carries source fields', function () {
        [$project, $user] = docsActor();

        $this->actingAs($user)->post("/{$project->key}/notes", [
            'title' => 'Mine',
            'body' => 'text',
            'source_path' => 'docs/a.md',
            'source_repository' => 'acme/handbook',
        ])->assertSessionHasNoErrors();

        expect($project->notes()->sole()->isSynced())->toBeFalse();
    });

    it('marks the note and links to the file', function () {
        [$project, $user] = docsActor();
        $note = Note::factory()->for($project)->synced('docs/a.md')->create();

        $this->actingAs($user)->get("/{$project->key}/notes/{$note->id}")
            ->assertInertia(fn ($page) => $page
                ->where('note.source', ['path' => 'docs/a.md', 'url' => 'https://github.com/acme/handbook/blob/HEAD/docs/a.md'])
                ->where('can.update', false)
                ->where('can.delete', false));
        $this->actingAs($user)->get("/{$project->key}/notes")
            ->assertInertia(fn ($page) => $page->where('notes.0.synced', true)->where('can.syncDocs', true));
        $this->actingAs($user)->get("/{$project->key}/board")
            ->assertInertia(fn ($page) => $page->where('notes.0.synced', true));
    });

    it('does not mark a manual note, or offer sync to a writer', function () {
        [$project, $user] = docsActor(OrganizationRole::Member, ProjectLevel::Write);
        $note = Note::factory()->for($project)->create();

        $this->actingAs($user)->get("/{$project->key}/notes/{$note->id}")
            ->assertInertia(fn ($page) => $page->where('note.source', null)->where('can.update', true));
        $this->actingAs($user)->get("/{$project->key}/notes")
            ->assertInertia(fn ($page) => $page->where('notes.0.synced', false)->where('can.syncDocs', false));
    });

    it('keeps the 50000 character limit for manual notes', function () {
        [$project, $user] = docsActor();

        $this->actingAs($user)->post("/{$project->key}/notes", ['title' => 'Long', 'body' => str_repeat('a', 50001)])
            ->assertSessionHasErrors('body');
    });

    it('hides synced notes from people who cannot see the project', function () {
        [$project] = docsActor();
        [, $stranger] = docsActor(OrganizationRole::Owner, organization: Organization::factory()->create());
        $note = Note::factory()->for($project)->synced()->create();

        $this->actingAs($stranger)->get("/{$project->key}/notes/{$note->id}")->assertForbidden();
        $this->actingAs($stranger)->get('/issues/board')
            ->assertInertia(fn ($page) => $page->has('notes', 0));
    });
});
