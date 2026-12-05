<?php

declare(strict_types=1);

use App\Actions\SyncProjectDocsAction;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeGitHub;

beforeEach(function () {
    config()->set('services.github.docs_token', 'secret-token-value');
    $this->trusted = trustForDocsSync();
});

/**
 * A project with sync already switched on, as it would be after moving
 * organization, plus its owner.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Project, 1: User}
 */
function ownedSyncedProject(Organization $organization, array $attributes = []): array
{
    $user = User::factory()->create();
    $organization->members()->attach($user->id, ['role' => OrganizationRole::Owner->value]);
    $project = projectInOrganization($organization, $user, ['github_repos' => ['acme/handbook'], ...$attributes]);
    DocsSync::factory()->for($project)->create();

    return [$project, $user];
}

function moveProject(Project $project, ?Organization $organization): void
{
    Project::query()->whereKey($project->id)->update(['organization_id' => $organization?->id]);
}

function fakeHandbook(): FakeGitHub
{
    $github = new FakeGitHub;
    $github->commit(['docs/a.md' => 'a']);
    FakeGitHub::serve([$github]);

    return $github;
}

dataset('untrusted settings', [
    'unset' => [null],
    'empty string' => [''],
    'whitespace only' => ['   '],
    'zero' => ['0'],
    'negative' => ['-{id}'],
    'trailing text' => ['{id}abc'],
    'decimal' => ['{id}.0'],
    'leading zero' => ['0{id}'],
    'a list' => ['{id},999'],
    'a name' => ['acme'],
    'another organization' => ['999999'],
]);

describe('the trusted organization setting', function () {
    it('lets nothing be synced unless it names the project\'s organization exactly', function (?string $setting) {
        Http::fake();
        [$project] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', $setting === null ? null : str_replace('{id}', (string) $this->trusted->id, $setting));

        app(SyncProjectDocsAction::class)->handle($project);

        Http::assertNothingSent();
        expect(Note::query()->count())->toBe(0);
    })->with('untrusted settings');

    it('accepts the id with surrounding whitespace or as a number', function (Closure $setting) {
        fakeHandbook();
        [$project] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', $setting($this->trusted->id));

        expect(app(SyncProjectDocsAction::class)->handle($project)?->status)->toBe(DocsSyncStatus::Succeeded);
    })->with([
        'padded' => [fn (int $id): string => " {$id} "],
        'integer' => [fn (int $id): int => $id],
    ]);

    it('does not read a boolean as organization 1', function () {
        Http::fake();
        [$project] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', true);

        app(SyncProjectDocsAction::class)->handle($project);

        expect($this->trusted->id)->toBe(1);
        Http::assertNothingSent();
    });

    it('is read from GITHUB_DOCS_ORGANIZATION_ID', function () {
        $_ENV['GITHUB_DOCS_ORGANIZATION_ID'] = $_SERVER['GITHUB_DOCS_ORGANIZATION_ID'] = '7';

        try {
            $services = require config_path('services.php');
        } finally {
            unset($_ENV['GITHUB_DOCS_ORGANIZATION_ID'], $_SERVER['GITHUB_DOCS_ORGANIZATION_ID']);
        }

        expect($services['github']['docs_organization_id'])->toBe('7');
    });
});

describe('an id that no organization has', function () {
    it('counts as unset in the nightly run, which warns and keeps existing notes', function () {
        Http::fake();
        Log::spy();
        [$project] = ownedSyncedProject($this->trusted);
        $note = Note::factory()->for($project)->synced()->create();
        config()->set('services.github.docs_organization_id', '999999');

        $this->artisan('docs:sync')
            ->expectsOutputToContain('no organization has that id')
            ->assertSuccessful();

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, '999999'));
        expect($note->fresh()->trashed())->toBeFalse()
            ->and($project->docsSync()->sole()->status)->toBeNull();
    });

    it('is warned about before the token is even set', function () {
        config()->set('services.github.docs_token', null);
        config()->set('services.github.docs_organization_id', '999999');

        $this->artisan('docs:sync')
            ->expectsOutputToContain('no organization has that id')
            ->assertSuccessful();
    });

    it('shows as untrusted on the settings page and is logged', function () {
        Log::spy();
        [$project, $user] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', '999999');

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('trusted', false));

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, '999999'));
    });

    it('logs nothing for a setting that names an organization or is left empty', function (bool $set) {
        Log::spy();
        [$project, $user] = ownedSyncedProject($this->trusted);

        if (! $set) {
            config()->set('services.github.docs_organization_id', '');
        }

        $this->actingAs($user)->get("/projects/{$project->key}/docs-sync")->assertOk();

        Log::shouldNotHaveReceived('warning');
    })->with(['names one' => true, 'empty' => false]);
});

describe('saving settings', function () {
    it('refuses to switch sync on outside the trusted organization, even for its owner', function () {
        Http::fake();
        [$project, $user] = ownedSyncedProject(Organization::factory()->create());
        $project->docsSync()->delete();

        $this->actingAs($user)
            ->put("/projects/{$project->key}/docs-sync", ['enabled' => true, 'repository' => 'acme/handbook', 'folder' => 'docs/'])
            ->assertSessionHasErrors('enabled');

        expect(DocsSync::query()->count())->toBe(0);
    });

    it('refuses to switch sync on while no organization is trusted', function () {
        [$project, $user] = ownedSyncedProject($this->trusted);
        $project->docsSync()->delete();
        config()->set('services.github.docs_organization_id', null);

        $this->actingAs($user)
            ->put("/projects/{$project->key}/docs-sync", ['enabled' => true, 'repository' => 'acme/handbook', 'folder' => 'docs/'])
            ->assertSessionHasErrors('enabled');

        expect(DocsSync::query()->count())->toBe(0);
    });

    it('still lets sync be switched off outside the trusted organization', function () {
        [$project, $user] = ownedSyncedProject(Organization::factory()->create());

        $this->actingAs($user)
            ->put("/projects/{$project->key}/docs-sync", ['enabled' => false])
            ->assertSessionHasNoErrors();

        expect($project->docsSync()->sole()->enabled)->toBeFalse();
    });

    it('tells the page whether the project\'s organization is trusted', function () {
        [$inside, $insider] = ownedSyncedProject($this->trusted);
        [$outside, $outsider] = ownedSyncedProject(Organization::factory()->create());

        $this->actingAs($insider)->get("/projects/{$inside->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('trusted', true));
        $this->actingAs($outsider)->get("/projects/{$outside->key}/docs-sync")
            ->assertInertia(fn ($page) => $page->where('trusted', false));
    });

    it('forbids a project admin who is not a member of the project\'s organization', function () {
        Queue::fake();
        [$project] = ownedSyncedProject($this->trusted);
        $removed = member($project, ProjectLevel::Admin);

        $this->actingAs($removed)->get("/projects/{$project->key}/docs-sync")->assertForbidden();
        $this->actingAs($removed)->put("/projects/{$project->key}/docs-sync", ['enabled' => false])->assertForbidden();
        $this->actingAs($removed)->post("/projects/{$project->key}/docs-sync/run")->assertForbidden();

        Queue::assertNothingPushed();
    });
});

describe('sync now', function () {
    it('refuses a project outside the trusted organization', function () {
        Queue::fake();
        [$project, $user] = ownedSyncedProject(Organization::factory()->create());

        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasErrors('sync');

        Queue::assertNothingPushed();
    });

    it('refuses while no organization is trusted', function () {
        Queue::fake();
        [$project, $user] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', '');

        $this->actingAs($user)->post("/projects/{$project->key}/docs-sync/run")->assertSessionHasErrors('sync');

        Queue::assertNothingPushed();
    });
});

describe('queued job', function () {
    it('rechecks when it runs, so a project that moved since it was asked for is not read', function (bool $toNoOrganization) {
        Http::fake();
        [$project] = ownedSyncedProject($this->trusted);
        $job = unserialize(serialize(new SyncProjectDocsJob($project)));
        moveProject($project, $toNoOrganization ? null : Organization::factory()->create());

        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        expect($project->docsSync()->sole()->error)->toBe(DocsSyncError::OrganizationNotTrusted)
            ->and(Note::query()->count())->toBe(0);
    })->with(['another organization' => false, 'no organization' => true]);

    it('does nothing when the setting was removed since it was asked for', function () {
        Http::fake();
        [$project] = ownedSyncedProject($this->trusted);
        config()->set('services.github.docs_organization_id', null);

        SyncProjectDocsJob::dispatchSync($project);

        Http::assertNothingSent();
    });
});

describe('write step', function () {
    it('writes nothing when the project leaves the trusted organization during the fetch', function () {
        [$project] = ownedSyncedProject($this->trusted);
        $elsewhere = Organization::factory()->create();
        Http::fake(function (Request $request) use ($project, $elsewhere) {
            if (str_contains($request->url(), '/git/blobs/')) {
                moveProject($project, $elsewhere);
            }

            return null;
        });
        fakeHandbook();

        expect(app(SyncProjectDocsAction::class)->handle($project))->toBeNull()
            ->and(Note::withTrashed()->count())->toBe(0);
    });
});

describe('nightly run', function () {
    it('reads only projects of the trusted organization', function () {
        $github = fakeHandbook();
        [$inside] = ownedSyncedProject($this->trusted);
        [$outside] = ownedSyncedProject(Organization::factory()->create());

        $this->artisan('docs:sync')
            ->expectsOutputToContain("{$outside->key}: failed")
            ->assertSuccessful();

        expect(Note::query()->pluck('project_id')->all())->toBe([$inside->id])
            ->and(array_count_values($github->requested)[''])->toBe(1);
    });

    it('sends nothing and keeps existing notes while no organization is trusted', function () {
        Http::fake();
        [$project] = ownedSyncedProject($this->trusted);
        $note = Note::factory()->for($project)->synced()->create();
        config()->set('services.github.docs_organization_id', null);

        $this->artisan('docs:sync')
            ->expectsOutputToContain('GITHUB_DOCS_ORGANIZATION_ID')
            ->assertSuccessful();

        Http::assertNothingSent();
        expect($note->fresh()->trashed())->toBeFalse()
            ->and($project->docsSync()->sole()->status)->toBeNull();
    });

    it('archives the synced notes of a project that left, and restores them if it returns', function (bool $archivedProject) {
        fakeHandbook();
        [$project] = ownedSyncedProject($this->trusted);
        $this->artisan('docs:sync')->assertSuccessful();
        $synced = Note::query()->sole();
        $manual = Note::factory()->for($project)->create();
        $project->forceFill(['archived_at' => $archivedProject ? now() : null])->save();
        moveProject($project, Organization::factory()->create());

        $this->artisan('docs:sync')->assertSuccessful();

        $sync = $project->docsSync()->sole();

        expect($synced->fresh()->trashed())->toBeTrue()
            ->and($manual->fresh()->trashed())->toBeFalse()
            ->and($sync->enabled)->toBeTrue()
            ->and($sync->status)->toBe(DocsSyncStatus::Failed)
            ->and($sync->error)->toBe(DocsSyncError::OrganizationNotTrusted)
            ->and($sync->head_sha)->toBeNull()
            ->and($sync->archived_count)->toBe(1);

        moveProject($project, $this->trusted);
        $project->forceFill(['archived_at' => null])->save();
        $this->artisan('docs:sync')->assertSuccessful();

        expect($synced->fresh()->trashed())->toBeFalse()
            ->and(Note::withTrashed()->count())->toBe(2);
    })->with(['active project' => false, 'archived project' => true]);
});

describe('linking a repository outside the trusted organization', function () {
    it('stays possible but never reaches GitHub', function (Closure $link) {
        Http::fake();
        [$project, $user] = ownedSyncedProject(Organization::factory()->create(), ['github_repos' => null]);
        $project->docsSync()->delete();

        $linked = $link->call($this, $project, $user);

        expect($linked->fresh()->github_repos)->toBe(['acme/secret']);

        $this->actingAs($user)
            ->put("/projects/{$linked->key}/docs-sync", ['enabled' => true, 'repository' => 'acme/secret', 'folder' => 'docs/'])
            ->assertSessionHasErrors('enabled');
        DocsSync::factory()->for($linked)->create(['repository' => 'acme/secret']);
        $this->actingAs($user)->post("/projects/{$linked->key}/docs-sync/run")->assertSessionHasErrors('sync');
        SyncProjectDocsJob::dispatchSync($linked);
        $this->artisan('docs:sync')->assertSuccessful();

        Http::assertNothingSent();
    })->with([
        'web update' => [function (Project $project, User $user): Project {
            $this->actingAs($user)->patch("/projects/{$project->id}", ['key' => $project->key, 'name' => 'x', 'github_repos' => ['acme/secret']])->assertSessionHasNoErrors();

            return $project;
        }],
        'web create' => [function (Project $project, User $user): Project {
            $this->actingAs($user)->post('/projects', ['key' => 'NEWP', 'name' => 'x', 'github_repos' => ['acme/secret']])->assertSessionHasNoErrors();

            return Project::query()->where('key', 'NEWP')->sole();
        }],
        'API update' => [function (Project $project, User $user): Project {
            $this->actingAs($user, 'sanctum')->patchJson("/api/projects/{$project->key}", ['key' => $project->key, 'name' => 'x', 'github_repos' => ['acme/secret']])->assertOk();

            return $project;
        }],
        'API create' => [function (Project $project, User $user): Project {
            $this->actingAs($user, 'sanctum')->postJson('/api/projects', ['key' => 'NEWA', 'name' => 'x', 'github_repos' => ['acme/secret']])->assertCreated();

            return Project::query()->where('key', 'NEWA')->sole();
        }],
    ]);
});
