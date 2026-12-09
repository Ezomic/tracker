<?php

declare(strict_types=1);

use App\Actions\PullAzureBoardsAction;
use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use App\Enums\IssueStatus;
use App\Enums\ProjectLevel;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\FakeAzureBoards;

function azureProject(array $sync = []): Project
{
    $project = Project::factory()->create();
    AzureSync::factory()->for($project)->create($sync);

    return $project;
}

function pull(Project $project): ?AzureSync
{
    return app(PullAzureBoardsAction::class)->handle($project);
}

function synced(Project $project, int $id): Issue
{
    return Issue::query()->where('project_id', $project->id)->where('external_ref', (string) $id)->sole();
}

beforeEach(function () {
    $this->azure = FakeAzureBoards::serve(new FakeAzureBoards);
});

describe('first import', function () {
    it('creates an issue per work item on the ticked boards', function () {
        $this->azure
            ->add(4, 'Inloggen en portaaltoegang', ['type' => 'Epic'])
            ->add(5, 'Inloggen via de algemene inlogpagina', ['parent' => 4, 'state' => 'Doing'])
            ->add(6, 'Een website taak', ['area' => 'Product\\Website']);
        $project = azureProject();

        $sync = pull($project);

        expect($sync->status)->toBe(AzureSyncStatus::Succeeded)
            ->and($sync->imported_count)->toBe(2)
            ->and(Issue::query()->where('project_id', $project->id)->count())->toBe(2);

        $epic = synced($project, 4);
        $task = synced($project, 5);

        expect($epic->title)->toBe('Inloggen en portaaltoegang')
            ->and($epic->source)->toBe('azure_devops')
            ->and($epic->azure_board)->toBe('Control center')
            ->and($epic->azure_rev)->toBe(1)
            ->and($epic->status)->toBe(IssueStatus::Backlog)
            ->and($task->parent_id)->toBe($epic->id)
            ->and($task->status)->toBe(IssueStatus::InProgress);
    });

    it('turns the description into markdown and keeps images as links', function () {
        $this->azure->add(5, 'Met beschrijving', [
            'description' => '<div><b>T-shirtmaat:</b> M</div><div><br> </div><div>&nbsp;</div><div><br> </div><div>Beschrijving</div><div><img src="https://dev.azure.com/acme/_apis/wit/attachments/1?fileName=a.png" alt="a.png"></div><script>x()</script>',
        ]);
        $project = azureProject();

        pull($project);

        expect(synced($project, 5)->description)
            ->toStartWith('**T-shirtmaat:** M')
            ->toContain("M\n\nBeschrijving")
            ->not->toMatch('/\n{3,}/')
            ->toContain('![a.png](https://dev.azure.com/acme/_apis/wit/attachments/1?fileName=a.png)')
            ->not->toContain('x()');
    });

    it('never writes to Azure', function () {
        $this->azure->add(4, 'Epic', ['type' => 'Epic'])->add(5, 'Task', ['parent' => 4]);

        pull(azureProject());

        expect($this->azure->methods())->toEqualCanonicalizing(['GET', 'POST']);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && ! str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/_apis/wit/wiql'));
        Http::assertNotSent(fn ($request) => in_array($request->method(), ['PATCH', 'PUT', 'DELETE'], true));
    });

    it('sends the token as basic auth to dev.azure.com only', function () {
        $this->azure->add(5, 'Task');

        pull(azureProject());

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://dev.azure.com/acme/')
            && $request->header('Authorization') === ['Basic '.base64_encode(':azure-secret-token')]);
        Http::assertNotSent(fn ($request) => ! str_starts_with($request->url(), 'https://dev.azure.com/'));
    });

    it('keeps who it is assigned to and who created it by name when they have no account here', function () {
        $this->azure->add(5, 'Task', [
            'assigned_to' => ['displayName' => ' Freelance Fred ', 'uniqueName' => 'fred@contractor.test'],
            'created_by' => 'Client Carla <carla@client.test>',
        ]);
        $project = azureProject();

        pull($project);

        $issue = synced($project, 5);

        expect($issue->assignee_id)->toBeNull()
            ->and($issue->assignee_name)->toBe('Freelance Fred')
            ->and($issue->reporter_name)->toBe('Client Carla')
            ->and($issue->owner_id)->toBeNull();
    });

    it('assigns the member whose email Azure signs them in with', function () {
        $project = azureProject();
        $dev = User::factory()->create(['email' => 'dev@example.com']);
        joinProjects($dev, $project, ProjectLevel::Write);
        User::factory()->create(['email' => 'outsider@example.com']);
        $this->azure
            ->add(5, 'Mine', ['assigned_to' => ['displayName' => 'Dev', 'uniqueName' => 'Dev@Example.com']])
            ->add(6, 'Not a member', ['assigned_to' => ['displayName' => 'Outsider', 'uniqueName' => 'outsider@example.com']])
            ->add(7, 'Nobody', ['assigned_to' => ['displayName' => '  '], 'created_by' => 'Just A Name'])
            ->add(8, 'Long name', ['assigned_to' => ['displayName' => str_repeat('é', 300)]]);

        pull($project);

        expect(synced($project, 5)->assignee_id)->toBe($dev->id)
            ->and(synced($project, 5)->assignee_name)->toBeNull()
            ->and(synced($project, 6)->assignee_id)->toBeNull()
            ->and(synced($project, 6)->assignee_name)->toBe('Outsider')
            ->and(synced($project, 7)->assignee_name)->toBeNull()
            ->and(synced($project, 7)->reporter_name)->toBe('Just A Name')
            ->and(synced($project, 8)->assignee_name)->toBe(str_repeat('é', 255));
    });

    it('leaves the assignee alone on later runs', function () {
        $this->azure->add(5, 'Task', ['assigned_to' => ['displayName' => 'Freelance Fred']]);
        $project = azureProject();
        pull($project);
        synced($project, 5)->forceFill(['assignee_name' => 'Someone Else'])->save();

        $this->azure->change(5, ['title' => 'Renamed', 'assigned_to' => ['displayName' => 'Another']]);
        pull($project);

        expect(synced($project, 5)->title)->toBe('Renamed')
            ->and(synced($project, 5)->assignee_name)->toBe('Someone Else');
    });
});

describe('later runs', function () {
    it('applies changes made in Azure', function () {
        $this->azure->add(5, 'Oude titel');
        $project = azureProject();
        pull($project);

        $this->travel(1)->minutes();
        $this->azure->change(5, ['title' => 'Nieuwe titel', 'state' => 'Done']);
        $sync = pull($project);

        $issue = synced($project, 5);
        expect($sync->updated_count)->toBe(1)
            ->and($issue->title)->toBe('Nieuwe titel')
            ->and($issue->status)->toBe(IssueStatus::Done)
            ->and($issue->closed_at)->not->toBeNull()
            ->and($issue->azure_rev)->toBe(2);
    });

    it('skips items whose revision it already has', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);

        $sync = pull($project);

        expect($sync->imported_count)->toBe(0)
            ->and($sync->updated_count)->toBe(0);
    });

    it('leaves an issue in review while Azure says Doing', function () {
        $this->azure->add(5, 'Taak', ['state' => 'Doing']);
        $project = azureProject();
        pull($project);
        synced($project, 5)->forceFill(['status' => IssueStatus::InReview])->save();

        $this->travel(1)->minutes();
        $this->azure->change(5, ['title' => 'Taak, aangepast']);
        pull($project);

        expect(synced($project, 5)->status)->toBe(IssueStatus::InReview);
    });

    it('archives an item deleted in Azure', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);

        $this->azure->delete(5);
        $sync = pull($project);

        $issue = synced($project, 5);
        expect($sync->archived_count)->toBe(1)
            ->and($issue->archived_at)->not->toBeNull()
            ->and($issue->archive_reason)->toBe(PullAzureBoardsAction::DELETED);
    });

    it('archives an item moved to a board that is not ticked, and restores it when it comes back', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);

        $this->travel(1)->minutes();
        $this->azure->change(5, ['area' => 'Product\\Website']);
        pull($project);

        expect(synced($project, 5)->archive_reason)->toBe(PullAzureBoardsAction::OFF_BOARD);

        $this->travel(1)->minutes();
        $this->azure->change(5, ['area' => 'Product\\Control center']);
        pull($project);

        expect(synced($project, 5)->archived_at)->toBeNull();
    });

    it('follows an item between two ticked boards', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject(['boards' => [
            ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ['team' => 'Website', 'area' => 'Product\\Website'],
        ]]);
        pull($project);

        $this->travel(1)->minutes();
        $this->azure->change(5, ['area' => 'Product\\Website']);
        pull($project);

        $issue = synced($project, 5);
        expect($issue->azure_board)->toBe('Website')
            ->and($issue->archived_at)->toBeNull();
    });

    it('leaves an issue archived by hand alone', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);
        synced($project, 5)->forceFill(['archived_at' => now(), 'archive_reason' => 'done for good'])->save();

        $this->travel(1)->minutes();
        $this->azure->change(5, ['title' => 'Nieuw']);
        pull($project);

        expect(synced($project, 5)->archived_at)->not->toBeNull();
    });

    it('imports the items of a newly ticked board', function () {
        $this->azure->add(5, 'Taak')->add(6, 'Website taak', ['area' => 'Product\\Website']);
        $project = azureProject();
        pull($project);

        $this->travel(1)->minutes();
        $project->azureSync->update(['boards' => [
            ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ['team' => 'Website', 'area' => 'Product\\Website'],
        ]]);
        pull($project);

        expect(synced($project, 6)->azure_board)->toBe('Website');
    });
});

describe('watermark and boards', function () {
    it('picks up an item changed while a run was reading', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);

        // Changed a moment before the next run starts, with a timestamp from just before the last one finished.
        $this->azure->change(5, ['title' => 'Laat gewijzigd']);
        $this->azure->items[5]['changed'] = now()->subMinute()->toIso8601ZuluString('millisecond');
        pull($project);

        expect(synced($project, 5)->title)->toBe('Laat gewijzigd');
    });

    it('archives nothing while no board is ticked', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        pull($project);

        $project->azureSync->update(['boards' => []]);
        $sync = pull($project);

        expect($sync->status)->toBe(AzureSyncStatus::Succeeded)
            ->and($sync->archived_count)->toBe(0)
            ->and(synced($project, 5)->archived_at)->toBeNull();
    });
});

describe('parents', function () {
    it('nests one level: an Issue with Tasks keeps them and gets no parent itself', function () {
        $this->azure
            ->add(1, 'Epic', ['type' => 'Epic'])
            ->add(2, 'Issue', ['type' => 'Issue', 'parent' => 1])
            ->add(3, 'Task', ['parent' => 2]);
        $project = azureProject();

        pull($project);

        expect(synced($project, 3)->parent_id)->toBe(synced($project, 2)->id)
            ->and(synced($project, 2)->parent_id)->toBeNull();
    });

    it('detaches an issue whose parent was removed in Azure', function () {
        $this->azure->add(1, 'Epic', ['type' => 'Epic'])->add(3, 'Task', ['parent' => 1]);
        $project = azureProject();
        pull($project);

        $this->travel(1)->minutes();
        $this->azure->change(3, ['parent' => null]);
        pull($project);

        expect(synced($project, 3)->parent_id)->toBeNull();
    });
});

describe('failures and guards', function () {
    it('records a rejected token', function () {
        $this->azure->fail(401);
        $project = azureProject();

        $sync = pull($project);

        expect($sync->status)->toBe(AzureSyncStatus::Failed)
            ->and($sync->error)->toBe(AzureSyncError::TokenRejected)
            ->and($sync->finished_at)->not->toBeNull();
    });

    it('maps Azure answers to errors', function (int $status, AzureSyncError $error) {
        $this->azure->fail($status);

        expect(pull(azureProject())->error)->toBe($error);
    })->with([
        'sign-in page' => [203, AzureSyncError::TokenRejected],
        'forbidden' => [403, AzureSyncError::Forbidden],
        'rate limited' => [429, AzureSyncError::RateLimited],
        'server error' => [500, AzureSyncError::AzureError],
    ]);

    it('keeps the watermark of the last good run after a failure', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();
        $watermark = pull($project)->watermark;

        $this->azure->fail(500);
        $sync = pull($project);

        expect($sync->watermark?->toIso8601String())->toBe($watermark?->toIso8601String());
    });

    it('does nothing while another run holds the lock', function () {
        $project = azureProject();
        Cache::lock(PullAzureBoardsAction::lockName($project->id), 60)->get();

        expect(pull($project))->toBeNull();
        expect($this->azure->requests)->toBe([]);
    });

    it('does nothing when sync is off', function () {
        $project = azureProject(['enabled' => false]);

        expect(pull($project))->toBeNull();
        expect($this->azure->requests)->toBe([]);
    });

    it('mails the admin once when a failure needs someone to act', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();

        $this->artisan('azure:sync')->expectsOutputToContain('1 imported')->assertSuccessful();

        $this->azure->fail(401);
        $this->artisan('azure:sync')->assertFailed();
        $this->artisan('azure:sync')->assertSuccessful();

        expect($project->azureSync->fresh()?->status)->toBe(AzureSyncStatus::Failed);
    });

    it('mails the admin about a passing Azure error only when the next run fails too', function (int $status) {
        $this->azure->add(5, 'Taak');
        azureProject();

        $this->azure->fail($status);
        $this->artisan('azure:sync')->assertSuccessful();
        $this->artisan('azure:sync')->assertFailed();
        $this->artisan('azure:sync')->assertSuccessful();
    })->with(['rate limited' => 429, 'server error' => 500]);

    it('stays quiet when a passing Azure error clears up by the next run', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();

        $this->azure->fail(500);
        $this->artisan('azure:sync')->assertSuccessful();
        $this->azure->fail(null);
        $this->artisan('azure:sync')->assertSuccessful();
        $this->azure->fail(500);
        $this->artisan('azure:sync')->assertSuccessful();

        expect($project->azureSync->fresh()?->failure_count)->toBe(1);
    });

    it('mails at once when a passing error turns into one that needs someone to act', function () {
        $this->azure->add(5, 'Taak');
        azureProject();

        $this->azure->fail(500);
        $this->artisan('azure:sync')->assertSuccessful();
        $this->azure->fail(401);
        $this->artisan('azure:sync')->assertFailed();
    });

    it('counts failures in a row and resets on success', function () {
        $this->azure->add(5, 'Taak');
        $project = azureProject();

        $this->azure->fail(500);
        pull($project);
        expect(pull($project)?->failure_count)->toBe(2);

        $this->azure->fail(null);
        expect(pull($project)?->failure_count)->toBe(0);
    });

    it('logs every failure with its reason', function () {
        Log::spy();
        $project = azureProject();
        $this->azure->fail(429);

        pull($project);

        Log::shouldHaveReceived('warning')->once()->with('Azure sync failed.', [
            'project' => $project->id,
            'error' => 'rate_limited',
            'failures_in_a_row' => 1,
        ]);
    });

    it('tells passing errors from ones that need someone to act', function (AzureSyncError $error, bool $transient) {
        expect($error->isTransient())->toBe($transient);
    })->with([
        [AzureSyncError::RateLimited, true],
        [AzureSyncError::Unreachable, true],
        [AzureSyncError::AzureError, true],
        [AzureSyncError::Changed, true],
        [AzureSyncError::TokenRejected, false],
        [AzureSyncError::ProjectNotFound, false],
        [AzureSyncError::Forbidden, false],
        [AzureSyncError::UnexpectedResponse, false],
        [AzureSyncError::Unexpected, false],
    ]);

    it('needs attention only for a failure, and for a passing one only from the second', function (?AzureSyncStatus $status, ?AzureSyncError $error, int $count, bool $needs) {
        $sync = new AzureSync(['status' => $status, 'error' => $error, 'failure_count' => $count]);

        expect($sync->needsAttention())->toBe($needs);
    })->with([
        'never ran' => [null, null, 0, false],
        'succeeded' => [AzureSyncStatus::Succeeded, null, 0, false],
        'failed without a reason' => [AzureSyncStatus::Failed, null, 1, false],
        'bad token once' => [AzureSyncStatus::Failed, AzureSyncError::TokenRejected, 1, true],
        'outage once' => [AzureSyncStatus::Failed, AzureSyncError::Unreachable, 1, false],
        'outage twice' => [AzureSyncStatus::Failed, AzureSyncError::Unreachable, 2, true],
        'outage thrice' => [AzureSyncStatus::Failed, AzureSyncError::Unreachable, 3, true],
    ]);

    it('stores the token encrypted', function () {
        $project = azureProject();

        $raw = DB::table('azure_syncs')->where('project_id', $project->id)->value('token');

        expect($raw)->not->toContain('azure-secret-token')
            ->and($project->azureSync->token)->toBe('azure-secret-token');
    });
});
