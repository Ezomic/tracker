<?php

use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\Invitation;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Services\Webhooks\HostResolver;
use App\Support\ReadinessCriteria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
| How an optional env var reaches config when an operator leaves it out:
| unset gives null, `KEY=` gives an empty string, `KEY="   "` gives spaces.
| Every one of them must read as "this integration is off".
*/
dataset('blank', [
    'unset' => [null],
    'empty string' => [''],
    'whitespace only' => ['   '],
]);

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function configureSso(): void
{
    config()->set('services.thijssensoftware.base_url', 'https://id.example.test');
    config()->set('services.thijssensoftware.client_id', 'client-id');
    config()->set('services.thijssensoftware.client_secret', 'client-secret');
}

/**
 * Answer webhook host lookups from a fixed map instead of DNS. A host missing
 * from the map does not resolve.
 *
 * @param  array<string, list<string>>  $map
 */
function resolveHosts(array $map): void
{
    app()->instance(HostResolver::class, new class($map) implements HostResolver
    {
        /** @param array<string, list<string>> $map */
        public function __construct(private array $map) {}

        public function resolve(string $host): array
        {
            return $this->map[$host] ?? [];
        }
    });
}

/**
 * Create a user who is a member of the given projects (Admin by default).
 */
function member(Project|array $projects, ProjectLevel $level = ProjectLevel::Admin): User
{
    return joinProjects(User::factory()->create(), $projects, $level);
}

/**
 * Grant an existing user the given level on the given project(s).
 *
 * @param  Project|array<int, Project>  $projects
 */
function joinProjects(User $user, Project|array $projects, ProjectLevel $level = ProjectLevel::Admin): User
{
    foreach (is_array($projects) ? $projects : [$projects] as $project) {
        $project->members()->syncWithoutDetaching([
            $user->id => ['level' => $level->value],
        ]);
    }

    return $user;
}

/**
 * Create an organization with a member in the given role, returning both.
 *
 * @return array{0: Organization, 1: User}
 */
function organizationWith(OrganizationRole $role = OrganizationRole::Owner): array
{
    $organization = Organization::factory()->create();
    $user = User::factory()->create();
    $organization->members()->attach($user->id, ['role' => $role->value]);

    return [$organization, $user];
}

/**
 * Make the organization, a new one by default, the only one whose projects may
 * read repositories with the shared docs token.
 */
function trustForDocsSync(?Organization $organization = null): Organization
{
    $organization ??= Organization::factory()->create();
    config()->set('services.github.docs_organization_id', (string) $organization->id);

    return $organization;
}

/**
 * An open invitation for the address, as registration requires one.
 *
 * @param  array<string, mixed>  $attributes
 */
function openInvitation(string $email, array $attributes = []): Invitation
{
    return Invitation::create([
        'organization_id' => Organization::factory()->create()->id,
        'email' => $email,
        'role' => OrganizationRole::Member,
        'token' => Invitation::hashToken(Str::random(40)),
        'expires_at' => now()->addDays(7),
        ...$attributes,
    ]);
}

/**
 * A project inside an organization, with the given user as a project member.
 *
 * @param  array<string, mixed>  $attributes
 */
function projectInOrganization(Organization $organization, User $member, array $attributes = []): Project
{
    $project = Project::factory()->create([...$attributes, 'organization_id' => $organization->id]);
    joinProjects($member, $project);

    return $project;
}

/**
 * A readiness checklist with every point rated the same, except the overrides.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function readinessCriteria(string $rating = 'met', array $overrides = []): array
{
    return [...array_fill_keys(ReadinessCriteria::KEYS, $rating), ...$overrides];
}

/**
 * A project in the trusted organization with Claude's repository chosen, its
 * owner, and a backlog ticket.
 *
 * @return array{0: User, 1: Project, 2: Issue}
 */
function agentProject(): array
{
    config()->set('services.github.agent_token', 'ghp-test');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    trustForDocsSync($organization);
    $project = projectInOrganization($organization, $user, [
        'key' => 'AGT',
        'github_repos' => ['https://github.com/Ezomic/tracker'],
        'agent_repo' => 'https://github.com/Ezomic/tracker',
    ]);
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export to PDF', 'status' => IssueStatus::Backlog]);

    return [$user, $project, $issue];
}

function fakeGitHubActions(int $dispatchStatus = 200, array $dispatchBody = ['workflow_run_id' => 7, 'html_url' => 'https://github.com/Ezomic/tracker/actions/runs/7']): void
{
    Http::fake([
        'api.github.com/repos/Ezomic/tracker/actions/workflows/claude-ticket.yml/dispatches' => Http::response($dispatchBody, $dispatchStatus),
        'api.github.com/repos/Ezomic/tracker' => Http::response(['default_branch' => 'main']),
    ]);
}

/** The handover artifact of a dev agent run: a commit bundle and, when given, its pull request text. */
function handoverZip(?string $text): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('work.bundle', 'bundle');

    if ($text !== null) {
        $zip->addFromString('pr.md', $text);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}
