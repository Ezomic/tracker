<?php

declare(strict_types=1);

use App\Actions\SyncProjectDocsAction;
use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use App\Jobs\SyncProjectDocsJob;
use App\Models\DocsSync;
use App\Models\Note;
use App\Models\Project;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeGitHub;

beforeEach(function () {
    config()->set('services.github.docs_token', 'secret-token-value');
    trustForDocsSync();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function syncedProject(string $repository = 'acme/handbook', string $folder = 'docs/', array $attributes = []): Project
{
    $project = Project::factory()->create([
        'organization_id' => (int) config('services.github.docs_organization_id'),
        'github_repos' => [$repository],
        ...$attributes,
    ]);
    DocsSync::factory()->for($project)->create(['repository' => $repository, 'folder' => $folder]);

    return $project;
}

function runSync(Project $project): ?DocsSync
{
    return app(SyncProjectDocsAction::class)->handle($project);
}

/**
 * @return array<string, string> source path => body of the live synced notes
 */
function syncedNotes(Project $project): array
{
    return Note::query()
        ->where('project_id', $project->id)
        ->whereNotNull('source_path')
        ->orderBy('source_path')
        ->pluck('body', 'source_path')
        ->all();
}

function github(array $files = ['docs/decisions.md' => "# Decision log\n\nFirst."]): FakeGitHub
{
    $github = new FakeGitHub;
    $github->commit($files);
    FakeGitHub::serve([$github]);

    return $github;
}

describe('first import', function () {
    it('imports every markdown file in the folder and nothing else', function () {
        github([
            'README.md' => 'root',
            'docs/decisions.md' => "# Decision log\n\nFirst.",
            'docs/plans/porting.markdown' => 'Porting plan',
            'docs/UPPER.MD' => 'shouting',
            'docs/image.png' => 'png',
            'docs/notes.md.bak' => 'backup',
            'docsish/other.md' => 'sibling folder',
            'src/docs/nested.md' => 'nested elsewhere',
        ]);
        $project = syncedProject();

        $sync = runSync($project);

        expect(array_keys(syncedNotes($project)))->toBe(['docs/UPPER.MD', 'docs/decisions.md', 'docs/plans/porting.markdown'])
            ->and($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and($sync->imported_count)->toBe(3)
            ->and($sync->updated_count)->toBe(0)
            ->and($sync->archived_count)->toBe(0)
            ->and($sync->head_sha)->toMatch('/^[0-9a-f]{40}$/')
            ->and($sync->finished_at)->not->toBeNull();
    });

    it('stores where the note came from and no author', function () {
        github();
        $project = syncedProject();

        runSync($project);

        $note = $project->notes()->sole();

        expect($note->user_id)->toBeNull()
            ->and($note->title)->toBe('Decision log')
            ->and($note->body)->toBe("# Decision log\n\nFirst.")
            ->and($note->source_repository)->toBe('acme/handbook')
            ->and($note->source_path)->toBe('docs/decisions.md')
            ->and($note->source_sha)->toBe(sha1("# Decision log\n\nFirst."))
            ->and($note->isSynced())->toBeTrue()
            ->and($note->sourceUrl())->toBe('https://github.com/acme/handbook/blob/HEAD/docs/decisions.md');
    });

    it('encodes odd file names in the link to the file', function () {
        github(['docs/a b/#1 ?.md' => 'x', 'docs/café.md' => 'y']);
        $project = syncedProject();

        runSync($project);

        expect($project->notes()->get()->map->sourceUrl()->sort()->values()->all())->toBe([
            'https://github.com/acme/handbook/blob/HEAD/docs/a%20b/%231%20%3F.md',
            'https://github.com/acme/handbook/blob/HEAD/docs/caf%C3%A9.md',
        ]);
    });

    it('titles a note after its leading heading, or else its file name', function (string $content, string $title) {
        github(['docs/porting-plan.md' => $content]);
        $project = syncedProject();

        runSync($project);

        expect($project->notes()->sole()->title)->toBe($title);
    })->with([
        'heading' => ["# The plan\ntext", 'The plan'],
        'heading after blank lines' => ["\n\n#   The plan  \ntext", 'The plan'],
        'closing hashes' => ["# The plan ##\n", 'The plan'],
        'windows line endings' => ["# The plan\r\ntext", 'The plan'],
        'byte order mark' => ["\xEF\xBB\xBF# The plan", 'The plan'],
        'front matter' => ["---\ntags: x\n---\n# The plan\n", 'The plan'],
        'second level heading' => ["## Part\n", 'porting-plan'],
        'heading further down' => ["intro\n# Later\n", 'porting-plan'],
        'empty heading' => ["# \ntext", 'porting-plan'],
        'empty file' => ['', 'porting-plan'],
    ]);

    it('cuts a long title at 200 characters', function () {
        github(['docs/a.md' => '# '.str_repeat('é', 300)]);
        $project = syncedProject();

        runSync($project);

        expect($project->notes()->sole()->title)->toBe(str_repeat('é', 200));
    });

    it('reads a nested folder, including one with unicode and spaces', function () {
        github(['project docs/Über/a.md' => 'in', 'project docs/b.md' => 'out']);
        $project = syncedProject(folder: 'project docs/Über/');

        runSync($project);

        expect(syncedNotes($project))->toBe(['project docs/Über/a.md' => 'in']);
    });

    it('follows the default branch whatever it is called', function () {
        $github = new FakeGitHub;
        $github->branch = 'release/2026';
        $github->commit(['docs/a.md' => 'x']);
        FakeGitHub::serve([$github]);
        $project = syncedProject();

        expect(runSync($project)->status)->toBe(DocsSyncStatus::Succeeded)
            ->and(syncedNotes($project))->toHaveCount(1);
    });

    it('reads a repository linked as a URL', function (string $linked) {
        github();
        $project = syncedProject(attributes: ['github_repos' => [$linked]]);

        expect(runSync($project)->status)->toBe(DocsSyncStatus::Succeeded);
    })->with([
        'https://github.com/acme/handbook',
        'https://github.com/acme/handbook.git',
        'https://www.github.com/Acme/Handbook/',
    ]);

    it('skips symbolic links', function () {
        $github = new FakeGitHub;
        $github->commit(['docs/a.md' => 'x', 'docs/link.md' => '../secret'], ['docs/link.md' => '120000']);
        FakeGitHub::serve([$github]);
        $project = syncedProject();

        runSync($project);

        expect(array_keys(syncedNotes($project)))->toBe(['docs/a.md']);
    });

    it('sends the token to GitHub and refuses to follow redirects', function () {
        github();
        runSync(syncedProject());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret-token-value')
            && str_starts_with($request->url(), 'https://api.github.com/'));
        Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://api.github.com/'));
    });

    it('leaves manual notes alone', function () {
        github();
        $project = syncedProject();
        $manual = Note::factory()->for($project)->create(['body' => 'mine']);

        runSync($project);
        runSync($project);

        expect($manual->fresh()->body)->toBe('mine')
            ->and($manual->fresh()->trashed())->toBeFalse();
    });
});

describe('later runs', function () {
    it('asks for nothing more when the head has not moved', function () {
        $github = github();
        $project = syncedProject();
        runSync($project);
        $github->requested = [];

        $sync = runSync($project);

        expect($github->requested)->toBe(['', '/git/ref/heads/main'])
            ->and($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and([$sync->imported_count, $sync->updated_count, $sync->archived_count])->toBe([0, 0, 0]);
    });

    it('applies only the files that changed', function () {
        $github = github(['docs/a.md' => 'a', 'docs/b.md' => 'b', 'docs/c.md' => 'c']);
        $project = syncedProject();
        runSync($project);
        $untouched = $project->notes()->where('source_path', 'docs/a.md')->sole();
        $changed = $project->notes()->where('source_path', 'docs/b.md')->sole();
        $this->travel(1)->days();
        $github->commit(['docs/b.md' => 'b2', 'docs/c.md' => null, 'docs/d.md' => 'd', 'src/x.md' => 'x']);
        $github->requested = [];

        $sync = runSync($project);

        expect(syncedNotes($project))->toBe(['docs/a.md' => 'a', 'docs/b.md' => 'b2', 'docs/d.md' => 'd'])
            ->and([$sync->imported_count, $sync->updated_count, $sync->archived_count])->toBe([1, 1, 1])
            ->and($sync->head_sha)->toBe($github->head())
            ->and($github->blobRequests())->toBe(2)
            ->and($untouched->fresh()->updated_at->equalTo($untouched->updated_at))->toBeTrue()
            ->and($changed->fresh()->id)->toBe($changed->id)
            ->and($changed->fresh()->updated_at->greaterThan($changed->updated_at))->toBeTrue()
            ->and(Note::onlyTrashed()->pluck('source_path')->all())->toBe(['docs/c.md']);
    });

    it('does not read the tree when nothing in the folder changed', function () {
        $github = github();
        $project = syncedProject();
        runSync($project);
        $github->commit(['src/app.php' => 'code', 'README.md' => 'x']);
        $github->requested = [];

        $sync = runSync($project);

        expect($sync->head_sha)->toBe($github->head())
            ->and(implode(' ', $github->requested))->not->toContain('/git/trees/');
    });

    it('archives the old note and creates a new one on a rename', function () {
        $github = github(['docs/old.md' => 'same']);
        $project = syncedProject();
        runSync($project);
        $old = $project->notes()->sole();
        $github->commit(['docs/old.md' => null, 'docs/new.md' => 'same']);

        $sync = runSync($project);

        expect($old->fresh()->trashed())->toBeTrue()
            ->and($project->notes()->sole()->id)->not->toBe($old->id)
            ->and($project->notes()->sole()->source_path)->toBe('docs/new.md')
            ->and([$sync->imported_count, $sync->archived_count])->toBe([1, 1]);
    });

    it('archives a note renamed out of the folder or to another extension', function (string $target) {
        $github = github(['docs/a.md' => 'a']);
        $project = syncedProject();
        runSync($project);
        $github->commit(['docs/a.md' => null, $target => 'a']);

        runSync($project);

        expect(syncedNotes($project))->toBe([]);
    })->with(['archive/a.md', 'docs/a.txt']);

    it('imports a file renamed into the folder', function () {
        $github = github(['drafts/a.md' => 'a']);
        $project = syncedProject();
        runSync($project);
        $github->commit(['drafts/a.md' => null, 'docs/a.md' => 'a']);

        runSync($project);

        expect(syncedNotes($project))->toBe(['docs/a.md' => 'a']);
    });

    it('brings the same note back when a deleted file returns', function () {
        $github = github(['docs/a.md' => 'a']);
        $project = syncedProject();
        runSync($project);
        $id = $project->notes()->sole()->id;
        $github->commit(['docs/a.md' => null]);
        runSync($project);
        $github->commit(['docs/a.md' => 'a']);

        $sync = runSync($project);

        expect($project->notes()->sole()->id)->toBe($id)
            ->and($sync->imported_count)->toBe(1)
            ->and(Note::withTrashed()->count())->toBe(1);
    });

    it('imports everything again after a force push removed the stored commit', function () {
        $github = github(['docs/a.md' => 'a', 'docs/gone.md' => 'g']);
        $project = syncedProject();
        runSync($project);
        $github->forcePush(['docs/a.md' => 'a', 'docs/new.md' => 'n']);
        $github->requested = [];

        $sync = runSync($project);

        expect(syncedNotes($project))->toBe(['docs/a.md' => 'a', 'docs/new.md' => 'n'])
            ->and($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and($sync->head_sha)->toBe($github->head())
            ->and($github->blobRequests())->toBe(1);
    });

    it('imports everything again when the comparison cannot be trusted', function (array $comparison) {
        $github = github(['docs/a.md' => 'a', 'docs/b.md' => 'b']);
        $project = syncedProject();
        $base = $github->head();
        runSync($project);
        $github->commit(['docs/a.md' => 'a2', 'docs/b.md' => null]);
        $github->overrideComparison($base, $comparison);

        runSync($project);

        expect(syncedNotes($project))->toBe(['docs/a.md' => 'a2']);
    })->with([
        'truncated at 300 files' => [['status' => 'ahead', 'files' => array_fill(0, 300, ['filename' => 'src/x', 'status' => 'modified'])]],
        'diverged' => [['status' => 'diverged', 'files' => []]],
        'behind' => [['status' => 'behind', 'files' => []]],
        'no file list' => [['status' => 'ahead']],
    ]);

    it('trusts a comparison of 299 files', function () {
        $github = github(['docs/a.md' => 'a', 'docs/b.md' => 'b']);
        $project = syncedProject();
        $base = $github->head();
        runSync($project);
        $github->commit(['docs/a.md' => 'a2', 'docs/b.md' => 'b2']);
        $github->overrideComparison($base, ['status' => 'ahead', 'files' => [
            ['filename' => 'docs/a.md', 'status' => 'modified'],
            ...array_fill(0, 298, ['filename' => 'src/x', 'status' => 'modified']),
        ]]);

        runSync($project);

        expect(syncedNotes($project))->toBe(['docs/a.md' => 'a2', 'docs/b.md' => 'b']);
    });

    it('replaces the notes when the folder or repository is changed', function () {
        $handbook = new FakeGitHub;
        $handbook->commit(['docs/a.md' => 'a', 'wiki/w.md' => 'w']);
        $other = new FakeGitHub('acme/other');
        $other->commit(['wiki/w.md' => 'other w']);
        FakeGitHub::serve([$handbook, $other]);
        $project = syncedProject(attributes: ['github_repos' => ['acme/handbook', 'acme/other']]);
        runSync($project);

        $project->docsSync->update(['folder' => 'wiki/', 'head_sha' => null]);
        runSync($project);

        expect(syncedNotes($project))->toBe(['wiki/w.md' => 'w']);

        $project->docsSync->update(['repository' => 'acme/other', 'head_sha' => null]);
        runSync($project);

        expect(syncedNotes($project))->toBe(['wiki/w.md' => 'other w'])
            ->and($project->notes()->sole()->source_repository)->toBe('acme/other');
    });

    it('archives everything and says so when the folder is gone', function () {
        $github = github(['docs/a.md' => 'a', 'README.md' => 'x']);
        $project = syncedProject();
        runSync($project);
        $github->commit(['docs/a.md' => null]);

        $sync = runSync($project);

        expect(syncedNotes($project))->toBe([])
            ->and($sync->status)->toBe(DocsSyncStatus::Partial)
            ->and($sync->error)->toBe(DocsSyncError::FolderMissing);

        $github->commit(['README.md' => 'y']);
        expect(runSync($project)->error)->toBe(DocsSyncError::FolderMissing);

        $github->commit(['docs/a.md' => 'back']);
        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and($sync->error)->toBeNull();
    });

    it('treats a file where the folder should be as a missing folder', function () {
        github(['docs' => 'a file', 'README.md' => 'x']);

        expect(runSync(syncedProject())->error)->toBe(DocsSyncError::FolderMissing);
    });
});

describe('files that cannot be imported', function () {
    it('imports a file of exactly 200000 characters and skips a longer one', function () {
        github(['docs/ok.md' => str_repeat('é', 200000), 'docs/long.md' => str_repeat('a', 200001)]);
        $project = syncedProject();

        $sync = runSync($project);

        expect(array_keys(syncedNotes($project)))->toBe(['docs/ok.md'])
            ->and($sync->status)->toBe(DocsSyncStatus::Partial)
            ->and($sync->skipped)->toBe(['docs/long.md' => 'too_large']);
    });

    it('does not download a file that cannot fit', function () {
        $github = github(['docs/huge.md' => str_repeat('a', 800004)]);
        $project = syncedProject();

        $sync = runSync($project);

        expect($sync->skipped)->toBe(['docs/huge.md' => 'too_large'])
            ->and($github->blobRequests())->toBe(0);
    });

    it('skips text that is not UTF-8 and binary files', function () {
        github([
            'docs/latin1.md' => "caf\xE9",
            'docs/binary.md' => "\x89PNG\r\n\x1a\n\x00\x00",
            'docs/nul.md' => "text\x00text",
            'docs/ok.md' => 'fine',
        ]);
        $project = syncedProject();

        $sync = runSync($project);

        expect(array_keys(syncedNotes($project)))->toBe(['docs/ok.md'])
            ->and($sync->skipped)->toEqualCanonicalizing([
                'docs/binary.md' => 'binary',
                'docs/latin1.md' => 'not_utf8',
                'docs/nul.md' => 'binary',
            ]);
    });

    it('archives the note of a file that stopped being importable, and keeps reporting it until it is fixed', function () {
        $github = github(['docs/a.md' => 'fine', 'docs/b.md' => 'b']);
        $project = syncedProject();
        runSync($project);
        $github->commit(['docs/a.md' => "bad\xE9"]);

        $sync = runSync($project);

        expect(array_keys(syncedNotes($project)))->toBe(['docs/b.md'])
            ->and($sync->archived_count)->toBe(1);

        $github->commit(['docs/b.md' => 'b2']);
        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Partial)
            ->and($sync->skipped)->toBe(['docs/a.md' => 'not_utf8']);

        expect(runSync($project)->status)->toBe(DocsSyncStatus::Partial);

        $github->commit(['docs/a.md' => 'fixed']);
        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and($sync->skipped)->toBeNull();
    });

    it('forgets a skipped file that was deleted', function () {
        $github = github(['docs/a.md' => "bad\xE9"]);
        $project = syncedProject();
        runSync($project);
        $github->commit(['docs/a.md' => null, 'docs/b.md' => 'b']);

        expect(runSync($project)->skipped)->toBeNull();
    });

    it('refuses more than 500 files', function () {
        $files = [];

        for ($i = 0; $i < 501; $i++) {
            $files["docs/{$i}.md"] = 'x';
        }

        $github = github($files);
        $project = syncedProject();

        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Failed)
            ->and($sync->error)->toBe(DocsSyncError::TooMuch)
            ->and($github->blobRequests())->toBe(0)
            ->and(syncedNotes($project))->toBe([]);
    });

    it('refuses more than 20 MB in one run', function () {
        $paths = array_map(fn (int $i): string => "docs/{$i}.md", range(1, 27));
        // One string shared by every file, so the test itself stays small.
        github(array_fill_keys($paths, str_repeat('a', 799000)));

        expect(runSync(syncedProject())->error)->toBe(DocsSyncError::TooMuch);
    });

    it('fails when GitHub cannot list the whole folder', function () {
        $github = github();
        $github->treeTruncated = true;
        $project = syncedProject();

        expect(runSync($project)->error)->toBe(DocsSyncError::TreeTruncated)
            ->and(syncedNotes($project))->toBe([]);
    });
});

describe('failures', function () {
    it('records an API error without touching notes or the stored commit', function (string $at, int $status, array $headers, DocsSyncError $error) {
        $github = github(['docs/a.md' => 'a', 'docs/b.md' => 'b']);
        $project = syncedProject();
        runSync($project);
        $before = $project->docsSync()->sole();
        $github->commit(['docs/a.md' => null, 'docs/b.md' => 'b2', 'docs/c.md' => 'c']);
        $github->fail($at, $status, $headers);

        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Failed)
            ->and($sync->error)->toBe($error)
            ->and($sync->head_sha)->toBe($before->head_sha)
            ->and($sync->succeeded_at->equalTo($before->succeeded_at))->toBeTrue()
            ->and(syncedNotes($project))->toBe(['docs/a.md' => 'a', 'docs/b.md' => 'b']);

        $github->recover();

        expect(runSync($project)->status)->toBe(DocsSyncStatus::Succeeded)
            ->and(syncedNotes($project))->toBe(['docs/b.md' => 'b2', 'docs/c.md' => 'c']);
    })->with([
        'bad token' => ['', 401, [], DocsSyncError::TokenRejected],
        'repository hidden' => ['', 404, [], DocsSyncError::RepositoryNotFound],
        'forbidden' => ['', 403, [], DocsSyncError::Forbidden],
        'primary rate limit' => ['/compare/', 403, ['X-RateLimit-Remaining' => '0'], DocsSyncError::RateLimited],
        'secondary rate limit' => ['/git/blobs/', 403, ['Retry-After' => '60'], DocsSyncError::RateLimited],
        'too many requests' => ['/git/trees/', 429, [], DocsSyncError::RateLimited],
        'renamed repository' => ['', 301, ['Location' => 'https://evil.example.com/x'], DocsSyncError::RepositoryMoved],
        'server error on a blob' => ['/git/blobs/', 500, [], DocsSyncError::GitHubError],
        'blob disappeared' => ['/git/blobs/', 404, [], DocsSyncError::GitHubError],
        'server error on compare' => ['/compare/', 502, [], DocsSyncError::GitHubError],
    ]);

    it('records a connection failure', function () {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $project = syncedProject();

        expect(runSync($project)->error)->toBe(DocsSyncError::Unreachable);
    });

    it('records an empty repository', function () {
        FakeGitHub::serve([new FakeGitHub]);

        expect(runSync(syncedProject())->error)->toBe(DocsSyncError::RepositoryEmpty);
    });

    it('records an answer it does not understand', function (array $answer) {
        Http::fake(['*' => Http::response($answer)]);
        $project = syncedProject();

        expect(runSync($project)->error)->toBe(DocsSyncError::UnexpectedResponse);
    })->with([
        'no branch' => [[]],
        'odd branch' => [['default_branch' => ['x']]],
        'no sha' => [['default_branch' => 'main']],
        'odd sha' => [['default_branch' => 'main', 'object' => ['sha' => '../../x']]],
    ]);

    it('reports an unforeseen error and releases the lock', function () {
        $github = github();
        $project = syncedProject();
        Note::saving(fn () => throw new RuntimeException('disk full'));

        expect(runSync($project)->error)->toBe(DocsSyncError::Unexpected)
            ->and($project->docsSync()->sole()->head_sha)->toBeNull()
            ->and(Cache::lock(SyncProjectDocsAction::lockName($project->id))->get())->toBeTrue();
    });

    it('applies all of a run or none of it', function () {
        $github = github(['docs/a.md' => 'a', 'docs/b.md' => 'b']);
        $project = syncedProject();
        $saved = 0;
        Note::saving(function () use (&$saved): void {
            throw_if(++$saved === 2, new RuntimeException('disk full'));
        });

        runSync($project);

        expect(Note::withTrashed()->count())->toBe(0);
    });

    it('keeps a token that cannot be sent out of the error', function () {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.($message->context['exception'] ?? '');
        });
        config()->set('services.github.docs_token', "secret-token\x01value");
        Http::fake(['*' => Http::response([], 500)]);
        $project = syncedProject();

        expect(runSync($project)->status)->toBe(DocsSyncStatus::Failed)
            ->and(implode("\n", $lines))->not->toContain('secret-token');
    });

    it('never writes the token to the log or the record', function () {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.json_encode($message->context);
        });
        $github = github();
        $github->fail('', 401);
        $project = syncedProject();

        runSync($project);

        expect(implode("\n", $lines).json_encode($project->docsSync()->sole()->toArray()))
            ->not->toContain('secret-token-value');
    });
});

describe('what may be read', function () {
    it('refuses a repository the project no longer links', function (?array $linked) {
        Http::fake();
        $project = syncedProject();
        $project->update(['github_repos' => $linked]);

        $sync = runSync($project);

        expect($sync->error)->toBe(DocsSyncError::RepositoryNotLinked);
        Http::assertNothingSent();
    })->with([
        'no repositories' => [null],
        'another repository' => [['acme/other']],
        'a longer name' => [['acme/handbook-public']],
        'another host' => [['https://gitlab.com/acme/handbook']],
    ]);

    it('never builds a request from a stored value that is not a repository', function (string $repository) {
        Http::fake();
        $project = syncedProject(attributes: ['github_repos' => [$repository]]);
        $project->docsSync->update(['repository' => $repository]);

        expect(runSync($project)->error)->toBe(DocsSyncError::RepositoryNotLinked);
        Http::assertNothingSent();
    })->with(['acme/..', '../acme', 'acme/handbook/contents', 'acme/handbook?x=1', "acme/handbook\n", 'acme']);

    it('gives two projects linking one repository their own notes', function () {
        $github = github(['docs/a.md' => 'a', 'wiki/w.md' => 'w']);
        $first = syncedProject();
        $second = syncedProject(folder: 'wiki/');
        $third = syncedProject();

        runSync($first);
        runSync($second);
        runSync($third);
        $github->commit(['docs/a.md' => null]);
        runSync($first);

        expect(syncedNotes($first))->toBe([])
            ->and(syncedNotes($second))->toBe(['wiki/w.md' => 'w'])
            ->and(syncedNotes($third))->toBe(['docs/a.md' => 'a']);
    });

    it('does nothing without a token', function (?string $token) {
        config()->set('services.github.docs_token', $token);
        Http::fake();
        $project = syncedProject();

        expect(runSync($project))->toBeNull()
            ->and($project->docsSync()->sole()->status)->toBeNull();
        Http::assertNothingSent();
    })->with('blank');

    it('does nothing for a project that has sync switched off or never set up', function () {
        Http::fake();
        $off = syncedProject();
        $off->docsSync->update(['enabled' => false]);

        expect(runSync($off))->toBeNull()
            ->and(runSync(Project::factory()->create()))->toBeNull();
        Http::assertNothingSent();
    });
});

describe('concurrency', function () {
    it('stands aside while another run holds the project', function () {
        Http::fake();
        $project = syncedProject();
        Cache::lock(SyncProjectDocsAction::lockName($project->id), 60)->get();

        expect(runSync($project))->toBeNull();
        Http::assertNothingSent();
    });

    it('drops a run whose settings changed while it was fetching', function (Closure $change) {
        $project = syncedProject();
        // Registered first, so it runs before the fake repository answers.
        Http::fake(function (Request $request) use ($change, $project) {
            if (str_contains($request->url(), '/git/blobs/')) {
                $change($project);
            }

            return null;
        });
        github();

        expect(runSync($project))->toBeNull()
            ->and(Note::withTrashed()->count())->toBe(0)
            ->and($project->docsSync()->sole()->status)->toBeNull();
    })->with([
        'switched off' => [fn (Project $project) => DocsSync::query()->where('project_id', $project->id)->update(['enabled' => false])],
        'another folder' => [fn (Project $project) => DocsSync::query()->where('project_id', $project->id)->update(['folder' => 'wiki/'])],
        'repository unlinked' => [fn (Project $project) => Project::query()->whereKey($project->id)->update(['github_repos' => null])],
    ]);

    it('records no failure against settings that changed while the run was failing', function (Closure $change) {
        $project = syncedProject();
        Http::fake(function () use ($change, $project) {
            $change($project);

            return Http::response(['message' => 'nope'], 500);
        });

        expect(runSync($project))->toBeNull()
            ->and($project->docsSync()->sole()->status)->toBeNull();
    })->with([
        'switched off' => [fn (Project $project) => DocsSync::query()->where('project_id', $project->id)->update(['enabled' => false])],
        'another folder' => [fn (Project $project) => DocsSync::query()->where('project_id', $project->id)->update(['folder' => 'wiki/'])],
        'another repository' => [fn (Project $project) => DocsSync::query()->where('project_id', $project->id)->update(['repository' => 'acme/other'])],
    ]);

    it('reports no changes for a run that failed', function () {
        $github = github();
        $project = syncedProject();
        runSync($project);
        $github->fail('', 500);

        $sync = runSync($project);

        expect($sync->status)->toBe(DocsSyncStatus::Failed)
            ->and($sync->only(['imported_count', 'updated_count', 'archived_count']))
            ->toBe(['imported_count' => 0, 'updated_count' => 0, 'archived_count' => 0])
            ->and($sync->finished_at)->not->toBeNull();
    });
});

describe('docs:sync command', function () {
    it('syncs every switched-on, active project', function () {
        github();
        $on = syncedProject();
        $off = syncedProject();
        $off->docsSync->update(['enabled' => false]);
        $archived = syncedProject(attributes: ['archived_at' => now()]);

        $this->artisan('docs:sync')
            ->expectsOutputToContain("{$on->key}: 1 imported, 0 updated, 0 archived")
            ->assertSuccessful();

        expect(Note::query()->pluck('project_id')->all())->toBe([$on->id]);
    });

    it('fails on an infrastructure error, after trying every project', function (int $status) {
        $broken = new FakeGitHub('acme/broken');
        $broken->fail('', $status);
        $fine = new FakeGitHub;
        $fine->commit(['docs/a.md' => 'a']);
        FakeGitHub::serve([$broken, $fine]);
        $first = syncedProject('acme/broken');
        $second = syncedProject();

        $this->artisan('docs:sync')
            ->expectsOutputToContain("{$first->key}: failed")
            ->expectsOutputToContain("{$second->key}: 1 imported")
            ->assertFailed();
    })->with(['token rejected' => 401, 'forbidden' => 403, 'rate limited' => 429, 'server error' => 500]);

    it('succeeds but says so when a project admin has to fix the setup', function (Closure $break) {
        github();
        $project = $break();

        $this->artisan('docs:sync')
            ->expectsOutputToContain("{$project->key}: failed")
            ->assertSuccessful();

        expect($project->docsSync()->sole()->status)->toBe(DocsSyncStatus::Failed);
    })->with([
        'unlinked repository' => [fn () => tap(syncedProject(), fn (Project $project) => $project->update(['github_repos' => null]))],
        'missing repository' => [fn () => syncedProject('acme/missing')],
    ]);

    it('only counts errors outside a project admin\'s reach as failures of the command', function () {
        $infrastructure = array_values(array_filter(
            DocsSyncError::cases(),
            fn (DocsSyncError $error): bool => $error->isInfrastructure(),
        ));

        expect($infrastructure)->toBe([
            DocsSyncError::TokenRejected,
            DocsSyncError::Forbidden,
            DocsSyncError::RateLimited,
            DocsSyncError::Unreachable,
            DocsSyncError::GitHubError,
            DocsSyncError::UnexpectedResponse,
            DocsSyncError::Unexpected,
        ]);
    });

    it('succeeds but names skipped files', function () {
        github(['docs/bad.md' => "\xE9"]);
        syncedProject();

        $this->artisan('docs:sync')
            ->expectsOutputToContain('docs/bad.md')
            ->assertSuccessful();
    });

    it('says it is not configured without a token', function (?string $token) {
        config()->set('services.github.docs_token', $token);
        Http::fake();
        syncedProject();

        $this->artisan('docs:sync')
            ->expectsOutputToContain('GITHUB_DOCS_TOKEN')
            ->assertSuccessful();
        Http::assertNothingSent();
    })->with('blank');

    it('is scheduled nightly', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'docs:sync'));

        expect($event?->expression)->toBe('0 3 * * *');
    });
});

describe('queued run', function () {
    it('syncs the project', function () {
        github();
        $project = syncedProject();
        $project->docsSync->update(['requested_at' => now()]);

        SyncProjectDocsJob::dispatchSync($project);

        expect(syncedNotes($project))->toHaveCount(1)
            ->and($project->docsSync()->sole()->requested_at)->toBeNull();
    });

    it('records a job that died', function () {
        $project = syncedProject();
        $project->docsSync->update(['requested_at' => now()]);

        (new SyncProjectDocsJob($project))->failed(new RuntimeException('timeout'));

        $sync = $project->docsSync()->sole();

        expect($sync->status)->toBe(DocsSyncStatus::Failed)
            ->and($sync->error)->toBe(DocsSyncError::Unexpected)
            ->and($sync->requested_at)->toBeNull();
    });

    it('does not record a job that died over a newer success', function () {
        github();
        $project = syncedProject();
        $job = unserialize(serialize(new SyncProjectDocsJob($project)));
        runSync($project);

        $job->failed();

        $sync = $project->docsSync()->sole();

        expect($sync->status)->toBe(DocsSyncStatus::Succeeded)
            ->and($sync->error)->toBeNull()
            ->and($sync->imported_count)->toBe(1);
    });

    it('records a job that died on top of an earlier success', function () {
        github();
        $project = syncedProject();
        runSync($project);

        unserialize(serialize(new SyncProjectDocsJob($project)))->failed();

        expect($project->docsSync()->sole()->status)->toBe(DocsSyncStatus::Failed);
    });

    it('does not record a slow failing run over a newer success', function () {
        $project = syncedProject();
        $newer = ['head_sha' => str_repeat('c', 40), 'status' => DocsSyncStatus::Succeeded];
        Http::fake(function () use ($project, $newer) {
            DocsSync::query()->where('project_id', $project->id)->update($newer);

            return Http::response(['message' => 'nope'], 500);
        });

        expect(runSync($project))->toBeNull()
            ->and($project->docsSync()->sole()->status)->toBe(DocsSyncStatus::Succeeded);
    });

    it('is not handed to a second worker while it may still be running, whatever the server env says', function () {
        $_ENV['DB_QUEUE_RETRY_AFTER'] = $_SERVER['DB_QUEUE_RETRY_AFTER'] = '90';

        try {
            $queue = require config_path('queue.php');
        } finally {
            unset($_ENV['DB_QUEUE_RETRY_AFTER'], $_SERVER['DB_QUEUE_RETRY_AFTER']);
        }

        expect($queue['connections']['database']['retry_after'])
            ->toBeGreaterThan((new SyncProjectDocsJob(syncedProject()))->timeout);
    });

    it('goes on its own queue, away from login code and invitation mail', function () {
        Queue::fake();

        SyncProjectDocsJob::dispatch(syncedProject());

        Queue::assertPushedOn('docs', SyncProjectDocsJob::class);
    });

    it('is picked up by the local dev worker', function () {
        $queue = collect(DevCommands::commands())->firstWhere('name', 'queue');

        expect($queue['command'] ?? null)->toContain('--queue=default,docs');
    });

    it('is attempted once and is unique per project', function () {
        $project = syncedProject();
        $job = new SyncProjectDocsJob($project);

        expect($job->tries)->toBe(1)
            ->and($job->timeout)->toBeLessThan(SyncProjectDocsAction::LOCK_SECONDS)
            ->and($job->uniqueId())->toBe((string) $project->id);
    });
});
