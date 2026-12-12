<?php

declare(strict_types=1);

use App\Actions\PullAzureBoardsAction;
use App\Actions\PushIssueToAzureAction;
use App\Actions\RecordAzureConflictAction;
use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\PushIssueToAzureJob;
use App\Models\Activity;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\AzureDevOps\AzureSyncFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeAzureBoards;

function pushingProject(array $sync = []): Project
{
    $project = Project::factory()->create();
    AzureSync::factory()->for($project)->create(['push_enabled' => true, ...$sync]);

    return $project;
}

function pullFrom(Project $project): ?AzureSync
{
    return app(PullAzureBoardsAction::class)->handle($project);
}

function workItemIssue(Project $project, int $id): Issue
{
    return Issue::query()->where('project_id', $project->id)->where('external_ref', (string) $id)->sole();
}

/** An issue imported from Azure, with pushing switched on afterwards. */
function importedIssue(FakeAzureBoards $azure, array $fields = []): Issue
{
    $azure->add(5, 'Taak', $fields);
    $project = pushingProject();
    pullFrom($project);

    return workItemIssue($project, 5);
}

beforeEach(function () {
    $this->azure = FakeAzureBoards::serve(new FakeAzureBoards);
});

describe('new issues', function () {
    it('creates an Issue on the default board, which the board shows as a card', function () {
        $project = pushingProject();

        $issue = Issue::factory()->for($project)->create(['title' => 'Nieuw', 'description' => '**Vet** genoeg', 'status' => IssueStatus::InReview]);

        $issue->refresh();
        $item = $this->azure->items[(int) $issue->external_ref];

        expect($this->azure->writes)->toHaveCount(1)
            ->and($this->azure->writes[0]['type'])->toBe('Issue')
            ->and($item['title'])->toBe('Nieuw')
            ->and($item['area'])->toBe('Product\\Control center')
            ->and($item['state'])->toBe('Doing')
            ->and($item['description'])->toContain('<strong>Vet</strong>')
            ->and($issue->source)->toBe(AzureSync::SOURCE)
            ->and($issue->azure_board)->toBe('Control center')
            ->and($issue->azure_rev)->toBe($item['rev']);
    });

    it('skips its own revision on the next pull, without echoing anything back', function () {
        $project = pushingProject();
        $issue = Issue::factory()->for($project)->create(['title' => 'Nieuw']);

        $sync = pullFrom($project);

        expect($sync->imported_count)->toBe(0)
            ->and($sync->updated_count)->toBe(0)
            ->and($this->azure->writes)->toHaveCount(1)
            ->and($issue->refresh()->title)->toBe('Nieuw');
    });

    it('links a child to its synced parent, on the parent board, and makes the parent an Epic', function () {
        $this->azure->add(4, 'Ouder', ['area' => 'Product\\Website']);
        $project = pushingProject(['boards' => [
            ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ['team' => 'Website', 'area' => 'Product\\Website'],
        ]]);
        pullFrom($project);
        $parent = workItemIssue($project, 4);

        $child = Issue::factory()->for($project)->create(['parent_id' => $parent->id]);

        $item = $this->azure->items[(int) $child->refresh()->external_ref];
        expect($item['parent'])->toBe(4)
            ->and($item['area'])->toBe('Product\\Website')
            ->and($child->azure_board)->toBe('Website')
            ->and($item['type'])->toBe('Issue')
            ->and($this->azure->items[4]['type'])->toBe('Epic')
            ->and($parent->refresh()->azure_rev)->toBe($this->azure->items[4]['rev']);
    });

    it('files a child of an Issue as a Task, and leaves the Issue as it is', function () {
        $this->azure->add(4, 'Ouder', ['type' => 'Issue']);
        $project = pushingProject();
        pullFrom($project);
        $parent = workItemIssue($project, 4);

        $child = Issue::factory()->for($project)->create(['parent_id' => $parent->id]);

        expect($this->azure->items[(int) $child->refresh()->external_ref]['type'])->toBe('Task')
            ->and($this->azure->items[(int) $child->external_ref]['parent'])->toBe(4)
            ->and($this->azure->items[4]['type'])->toBe('Issue');
    });

    it('files a child of an Epic as an Issue', function () {
        $this->azure->add(4, 'Ouder', ['type' => 'Epic']);
        $project = pushingProject();
        pullFrom($project);
        $parent = workItemIssue($project, 4);

        $child = Issue::factory()->for($project)->create(['parent_id' => $parent->id]);

        expect($this->azure->items[(int) $child->refresh()->external_ref]['type'])->toBe('Issue')
            ->and($this->azure->items[4]['type'])->toBe('Epic');
    });

    it('creates a parent that is not in Azure yet first, as an Epic', function () {
        // Filed on a board while pushing was off for a moment: it belongs in Azure but is not there yet.
        $project = pushingProject(['push_enabled' => false]);
        $parent = Issue::factory()->for($project)->create(['title' => 'Ouder']);
        $parent->forceFill(['azure_board' => 'Control center'])->saveQuietly();
        $project->azureSync->update(['push_enabled' => true]);

        $child = Issue::factory()->for($project)->create(['parent_id' => $parent->id]);

        $parent->refresh();
        expect($this->azure->items[(int) $parent->external_ref]['type'])->toBe('Epic')
            ->and($this->azure->items[(int) $child->refresh()->external_ref]['parent'])->toBe((int) $parent->external_ref);
    });
});

describe('parents it cannot or need not send', function () {
    it('never creates a parent from before the sync, and does not keep trying', function () {
        $project = Project::factory()->create();
        $before = Issue::factory()->for($project)->create();
        AzureSync::factory()->for($project)->create(['push_enabled' => true]);

        $child = Issue::factory()->for($project)->create(['parent_id' => $before->id]);
        pullFrom($project);
        pullFrom($project);

        expect($this->azure->writes)->toHaveCount(1)
            ->and($this->azure->items[(int) $child->refresh()->external_ref]['parent'])->toBeNull()
            ->and($before->refresh()->source)->toBeNull();
    });

    it('does not keep sending a parent another app filed', function () {
        $issue = importedIssue($this->azure);
        $foreign = Issue::factory()->for($issue->project)->create(['source' => 'snag', 'external_ref' => 'x1']);

        $issue->update(['parent_id' => $foreign->id]);
        pullFrom($issue->project);

        expect($this->azure->writes)->toBe([]);
    });

    it('keeps the Azure parent of an issue the tracker shows without one', function () {
        $this->azure
            ->add(1, 'Epic', ['type' => 'Epic'])
            ->add(2, 'Issue', ['type' => 'Issue', 'parent' => 1])
            ->add(3, 'Task', ['parent' => 2]);
        $project = pushingProject();
        pullFrom($project);
        $middle = workItemIssue($project, 2);
        expect($middle->parent_id)->toBeNull();

        $middle->update(['title' => 'Issue, hernoemd']);
        pullFrom($project);
        pullFrom($project);

        expect($this->azure->items[2]['parent'])->toBe(1)
            ->and($this->azure->items[2]['title'])->toBe('Issue, hernoemd')
            ->and($this->azure->writes)->toHaveCount(1);
    });
});

describe('a lost answer', function () {
    it('adopts an item whose create answer got lost, instead of making a second', function () {
        Queue::fake();
        $project = pushingProject();
        $issue = Issue::factory()->for($project)->create(['title' => 'Eenmalig']);
        $this->azure->loseNextCreate = true;

        expect(fn () => app(PushIssueToAzureAction::class)->handle($issue))->toThrow(AzureSyncFailed::class);
        app(PushIssueToAzureAction::class)->handle($issue);

        $made = array_filter($this->azure->items, fn (array $item): bool => $item['title'] === 'Eenmalig');
        expect($made)->toHaveCount(1)
            ->and((int) $issue->refresh()->external_ref)->toBe(array_key_first($made));
    });

    it('does not adopt an item another issue is already linked to', function () {
        Queue::fake();
        $project = pushingProject();
        $first = Issue::factory()->for($project)->create(['title' => 'Zelfde titel']);
        app(PushIssueToAzureAction::class)->handle($first);
        $second = Issue::factory()->for($project)->create(['title' => 'Zelfde titel']);

        app(PushIssueToAzureAction::class)->handle($second);

        expect($second->refresh()->external_ref)->not->toBe($first->refresh()->external_ref)
            ->and(array_filter($this->azure->items, fn (array $item): bool => $item['title'] === 'Zelfde titel'))->toHaveCount(2);
    });

    it('keeps retrying while a sync run holds the lock, counting only errors', function () {
        $job = new PushIssueToAzureJob(Issue::factory()->create());

        expect($job->tries)->toBe(0)
            ->and($job->maxExceptions)->toBe(3)
            ->and($job->retryUntil()->greaterThan(now()))->toBeTrue();
    });
});

describe('edits', function () {
    it('sends a changed title with a revision test', function () {
        $issue = importedIssue($this->azure);

        $issue->update(['title' => 'Nieuwe titel']);

        $patch = $this->azure->writes[0];
        expect($patch['method'])->toBe('PATCH')
            ->and($patch['operations'][0])->toBe(['op' => 'test', 'path' => '/rev', 'value' => 1])
            ->and($patch['operations'])->toHaveCount(2)
            ->and($this->azure->items[5]['title'])->toBe('Nieuwe titel')
            ->and($issue->refresh()->azure_rev)->toBe(2);
    });

    it('sends a state change, and leaves review alone while Azure says Doing', function () {
        $issue = importedIssue($this->azure, ['state' => 'Doing']);

        $issue->forceFill(['status' => IssueStatus::InReview])->save();
        expect($this->azure->writes)->toBe([]);

        $issue->forceFill(['status' => IssueStatus::Done, 'closed_at' => now()])->save();
        expect($this->azure->written('System.State'))->toBe(['Done']);
    });

    it('moves the item when the board changes', function () {
        $this->azure->add(5, 'Taak');
        $project = pushingProject(['boards' => [
            ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ['team' => 'Website', 'area' => 'Product\\Website'],
        ]]);
        pullFrom($project);

        workItemIssue($project, 5)->forceFill(['azure_board' => 'Website'])->save();

        expect($this->azure->items[5]['area'])->toBe('Product\\Website');
    });

    it('removes the parent link when the parent is removed', function () {
        $this->azure->add(4, 'Epic', ['type' => 'Epic'])->add(5, 'Taak', ['parent' => 4]);
        $project = pushingProject();
        pullFrom($project);

        workItemIssue($project, 5)->update(['parent_id' => null]);

        expect($this->azure->items[5]['parent'])->toBeNull();
    });

    it('sends nothing when no synced field changed', function () {
        $issue = importedIssue($this->azure);

        $issue->forceFill(['priority' => 'high'])->save();
        $issue->forceFill(['description' => $issue->description])->save();

        expect($this->azure->writes)->toBe([]);
    });

    it('sends nothing while pushing is off, or for issues outside the sync', function () {
        $this->azure->add(5, 'Taak');
        $project = pushingProject(['push_enabled' => false]);
        pullFrom($project);

        workItemIssue($project, 5)->update(['title' => 'Alleen hier']);
        Issue::factory()->for($project)->create();
        Issue::factory()->create();

        expect($this->azure->writes)->toBe([]);
    });

    it('leaves out issues from before the sync, and those another app filed', function () {
        $project = Project::factory()->create();
        $before = Issue::factory()->for($project)->create();
        AzureSync::factory()->for($project)->create(['push_enabled' => true]);

        $before->update(['title' => 'Later']);
        Issue::factory()->for($project)->create(['source' => 'snag', 'external_ref' => 'x1']);

        expect($this->azure->writes)->toBe([])
            ->and($before->refresh()->azure_board)->toBeNull();
    });
});

describe('conflicts', function () {
    it('keeps Azure\'s value when both changed a field, and tells the assignee', function () {
        $issue = importedIssue($this->azure);
        $assignee = User::factory()->create();
        $issue->forceFill(['assignee_id' => $assignee->id])->saveQuietly();
        $this->azure->change(5, ['title' => 'Titel uit Azure']);

        $issue->update(['title' => 'Titel uit de tracker']);

        $conflict = Activity::query()->where('issue_id', $issue->id)->where('type', RecordAzureConflictAction::ACTIVITY)->sole();
        expect($issue->refresh()->title)->toBe('Titel uit Azure')
            ->and($this->azure->items[5]['title'])->toBe('Titel uit Azure')
            ->and($this->azure->written('System.Title'))->toBe([])
            ->and($conflict->data)->toBe(['field' => 'title', 'kept' => 'Titel uit Azure', 'lost' => 'Titel uit de tracker'])
            ->and($conflict->user_id)->toBeNull()
            ->and($assignee->notifications()->sole()->data['type'])->toBe(RecordAzureConflictAction::ACTIVITY)
            ->and($assignee->notifications()->sole()->data['actorName'])->toBe('Azure Boards');
    });

    it('tells the project admins when nobody is assigned', function () {
        $organization = Organization::factory()->create();
        $project = Project::factory()->create(['organization_id' => $organization->id]);
        AzureSync::factory()->for($project)->create(['push_enabled' => true]);
        $admin = User::factory()->create();
        $writer = User::factory()->create();
        $organization->members()->attach([$admin->id => ['role' => OrganizationRole::Member->value], $writer->id => ['role' => OrganizationRole::Member->value]]);
        joinProjects($admin, $project);
        joinProjects($writer, $project, ProjectLevel::Write);
        $this->azure->add(5, 'Taak');
        pullFrom($project);
        $this->azure->change(5, ['state' => 'Done']);

        workItemIssue($project, 5)->forceFill(['status' => IssueStatus::InProgress])->save();

        expect($admin->notifications()->count())->toBe(1)
            ->and($writer->notifications()->count())->toBe(0);
    });

    it('keeps both sides when they changed different fields', function () {
        $issue = importedIssue($this->azure);
        $this->azure->change(5, ['state' => 'Done']);

        $issue->update(['title' => 'Nieuwe titel']);

        expect($this->azure->items[5]['title'])->toBe('Nieuwe titel')
            ->and($this->azure->items[5]['state'])->toBe('Done')
            ->and($issue->refresh()->status)->toBe(IssueStatus::Done)
            ->and(Activity::query()->where('type', RecordAzureConflictAction::ACTIVITY)->exists())->toBeFalse();
    });

    it('reads the item again and retries when it changes during the write', function () {
        $issue = importedIssue($this->azure);
        $this->azure->beforeWrite = fn (FakeAzureBoards $azure) => $azure->change(5, ['description' => '<div>Uit Azure</div>']);

        $issue->update(['title' => 'Nieuwe titel']);

        expect($this->azure->writes)->toHaveCount(2)
            ->and($this->azure->items[5]['title'])->toBe('Nieuwe titel')
            ->and($issue->refresh()->description)->toBe('Uit Azure')
            ->and($issue->azure_rev)->toBe($this->azure->items[5]['rev']);
    });
});

describe('what is never sent', function () {
    it('sends nothing for an archive, and never deletes', function () {
        $issue = importedIssue($this->azure);

        $issue->forceFill(['archived_at' => now(), 'archive_reason' => 'klaar'])->save();
        $issue->update(['title' => 'Na archiveren']);

        expect($this->azure->writes)->toBe([]);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    });
});

describe('failures', function () {
    it('records a failed push on the sync, and the scheduled run sends it later', function () {
        Queue::fake();
        $project = pushingProject();
        $issue = Issue::factory()->for($project)->create(['title' => 'Later verstuurd']);
        $this->azure->failWrites(401);

        expect(fn () => app(PushIssueToAzureAction::class)->handle($issue))->toThrow(AzureSyncFailed::class);
        (new PushIssueToAzureJob($issue))->failed(new AzureSyncFailed(AzureSyncError::TokenRejected));

        expect($project->azureSync->fresh()?->status)->toBe(AzureSyncStatus::Failed)
            ->and($project->azureSync->fresh()?->error)->toBe(AzureSyncError::TokenRejected);

        $this->azure->failWrites(null);
        $this->artisan('azure:sync')->assertSuccessful();

        expect($issue->refresh()->external_ref)->not->toBeNull()
            ->and($project->azureSync->fresh()?->status)->toBe(AzureSyncStatus::Succeeded);
    });

    it('waits for a sync run that holds the lock', function () {
        Queue::fake();
        $project = pushingProject();
        $issue = Issue::factory()->for($project)->create();
        Cache::lock(PullAzureBoardsAction::lockName($project->id), 60)->get();

        expect(app(PushIssueToAzureAction::class)->handle($issue))->toBeFalse()
            ->and($this->azure->writes)->toBe([]);
    });

    it('queues the push on the docs queue', function () {
        Queue::fake();
        $project = pushingProject();

        Issue::factory()->for($project)->create();

        Queue::assertPushedOn('docs', PushIssueToAzureJob::class);
    });
});

describe('the issue page and settings', function () {
    it('moves an issue to another ticked board from the issue page', function () {
        $this->azure->add(5, 'Taak');
        $project = pushingProject(['boards' => [
            ['team' => 'Control center', 'area' => 'Product\\Control center'],
            ['team' => 'Website', 'area' => 'Product\\Website'],
        ]]);
        pullFrom($project);
        $issue = workItemIssue($project, 5);
        $user = joinProjects(User::factory()->create(), $project, ProjectLevel::Write);

        $this->actingAs($user)->get("/issues/{$issue->identifier}")
            ->assertInertia(fn ($page) => $page->where('azureBoardOptions', ['Control center', 'Website']));
        $this->actingAs($user)->patch("/issues/{$issue->identifier}/azure-board", ['board' => 'Nowhere'])->assertSessionHasErrors('board');
        $this->actingAs($user)->patch("/issues/{$issue->identifier}/azure-board", ['board' => 'Website'])->assertSessionHasNoErrors();

        expect($issue->refresh()->azure_board)->toBe('Website')
            ->and($this->azure->items[5]['area'])->toBe('Product\\Website');
    });

    it('lets only those who may edit the issue move it', function () {
        $issue = importedIssue($this->azure);
        $reader = joinProjects(User::factory()->create(), $issue->project, ProjectLevel::Read);

        $this->actingAs($reader)->patch("/issues/{$issue->identifier}/azure-board", ['board' => 'Control center'])->assertForbidden();
    });

    it('offers no boards for an issue outside the sync', function () {
        $project = Project::factory()->create();
        $issue = Issue::factory()->for($project)->create();
        AzureSync::factory()->for($project)->create(['push_enabled' => true]);
        $user = joinProjects(User::factory()->create(), $project, ProjectLevel::Write);

        $this->actingAs($user)->get("/issues/{$issue->identifier}")
            ->assertInertia(fn ($page) => $page->where('azureBoardOptions', []));
        $this->actingAs($user)->patch("/issues/{$issue->identifier}/azure-board", ['board' => 'Control center'])->assertSessionHasErrors('board');
    });

    it('saves the push switch, off unless asked for', function () {
        $organization = Organization::factory()->create();
        $project = Project::factory()->create(['organization_id' => $organization->id]);
        $admin = User::factory()->create();
        $organization->members()->attach($admin->id, ['role' => OrganizationRole::Member->value]);
        joinProjects($admin, $project);
        $settings = ['enabled' => true, 'organization' => 'acme', 'azure_project' => 'Product', 'token' => 'azure-secret-token', 'boards' => ['Control center'], 'default_board' => 'Control center'];

        $this->actingAs($admin)->put("/projects/{$project->key}/azure-sync", $settings)->assertSessionHasNoErrors();
        expect($project->azureSync()->sole()->push_enabled)->toBeFalse();

        $this->actingAs($admin)->put("/projects/{$project->key}/azure-sync", [...$settings, 'push_enabled' => true])->assertSessionHasNoErrors();
        expect($project->azureSync()->sole()->push_enabled)->toBeTrue()
            ->and($project->azureSync()->sole()->push_status_only)->toBeFalse();

        $this->actingAs($admin)->put("/projects/{$project->key}/azure-sync", [...$settings, 'push_enabled' => true, 'push_status_only' => true])->assertSessionHasNoErrors();
        expect($project->azureSync()->sole()->push_status_only)->toBeTrue();
        $this->actingAs($admin)->get("/projects/{$project->key}/azure-sync")
            ->assertInertia(fn ($page) => $page->where('settings.push_status_only', true));
    });
});

describe('status only', function () {
    /** An imported issue in a project that sends only the status. */
    function statusOnlyIssue(FakeAzureBoards $azure, array $fields = []): Issue
    {
        $issue = importedIssue($azure, $fields);
        $issue->project->azureSync()->update(['push_status_only' => true]);

        return $issue->refresh();
    }

    it('sends a status change and nothing else', function () {
        $issue = statusOnlyIssue($this->azure, ['state' => 'To Do']);

        $issue->forceFill(['title' => 'Andere titel', 'description' => 'Nieuwe tekst', 'status' => IssueStatus::InProgress])->save();

        expect($this->azure->writes)->toHaveCount(1)
            ->and($this->azure->written('System.State'))->toBe(['Doing'])
            ->and($this->azure->written('System.Title'))->toBe([])
            ->and($this->azure->written('System.Description'))->toBe([])
            ->and($this->azure->items[5]['title'])->toBe('Taak');
    });

    it('does not touch Azure for an edit that leaves the status alone', function () {
        $issue = statusOnlyIssue($this->azure);

        $issue->update(['title' => 'Andere titel', 'description' => 'Nieuwe tekst']);
        pullFrom($issue->project);

        expect($this->azure->writes)->toBe([])
            ->and($issue->refresh()->title)->toBe('Andere titel');
    });

    it('creates no work item for a new tracker issue', function () {
        $issue = statusOnlyIssue($this->azure);

        $new = Issue::factory()->for($issue->project)->create(['title' => 'Alleen hier']);
        pullFrom($issue->project);

        expect($this->azure->writes)->toBe([])
            ->and($new->refresh()->source)->toBeNull();
    });

    it('keeps held-back edits pending, so sending everything later still sends them', function () {
        $issue = statusOnlyIssue($this->azure, ['state' => 'To Do']);
        $issue->forceFill(['title' => 'Andere titel', 'status' => IssueStatus::InProgress])->save();

        $issue->project->azureSync()->update(['push_status_only' => false]);
        pullFrom($issue->project);

        expect($this->azure->items[5]['title'])->toBe('Andere titel')
            ->and($this->azure->items[5]['state'])->toBe('Doing');
    });
});

describe('pulling after this slice', function () {
    it('keeps a tracker edit when Azure changed another field', function () {
        $issue = importedIssue($this->azure);
        AzureSync::query()->update(['push_enabled' => false]);
        $issue->update(['title' => 'Tracker titel']);
        $this->travel(1)->minutes();
        $this->azure->change(5, ['state' => 'Done']);

        pullFrom($issue->project);

        expect($issue->refresh()->title)->toBe('Tracker titel')
            ->and($issue->status)->toBe(IssueStatus::Done);
    });

    it('logs a conflict when both changed the same field', function () {
        $issue = importedIssue($this->azure);
        AzureSync::query()->update(['push_enabled' => false]);
        $issue->update(['title' => 'Tracker titel']);
        $this->travel(1)->minutes();
        $this->azure->change(5, ['title' => 'Azure titel']);

        pullFrom($issue->project);

        expect($issue->refresh()->title)->toBe('Azure titel')
            ->and(Activity::query()->where('issue_id', $issue->id)->where('type', RecordAzureConflictAction::ACTIVITY)->exists())->toBeTrue();
    });

    it('sends tracker changes before pulling, once pushing is on', function () {
        $issue = importedIssue($this->azure);
        AzureSync::query()->update(['push_enabled' => false]);
        $issue->update(['title' => 'Bewaard voor later']);
        AzureSync::query()->update(['push_enabled' => true]);

        pullFrom($issue->project);

        expect($this->azure->items[5]['title'])->toBe('Bewaard voor later');
    });
});
