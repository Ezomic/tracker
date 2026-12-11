<?php

declare(strict_types=1);

use App\Actions\CheckIssueReadinessAction;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Jobs\CheckIssueReadinessJob;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Services\Integrations;
use App\Services\Readiness\ReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeReadinessChecker;

/**
 * A ticket in an organization that switched Claude on, and a user who can edit it.
 *
 * @return array{0: User, 1: Issue, 2: Project}
 */
function readinessTicket(): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['claude_enabled' => true]);
    $issue = Issue::factory()->create([
        'project_id' => $project->id,
        'title' => 'Export the board to PDF',
        'description' => 'Add an export button.',
    ]);

    return [$user, $issue, $project];
}

/**
 * @param  array<string, mixed>|ReadinessCheckFailed  $result
 */
function fakeReadiness(array|ReadinessCheckFailed $result): FakeReadinessChecker
{
    $checker = new FakeReadinessChecker($result);
    app()->instance(ReadinessChecker::class, $checker);

    return $checker;
}

function notReady(): array
{
    return [
        'criteria' => readinessCriteria('met', ['result' => 'missing', 'data' => 'partial']),
        'summary' => 'The layout of the PDF is not described.',
        'gaps' => [
            gap('result', 'What the PDF should contain', 'Which columns go in the PDF?'),
            gap('data', '  ', 'Dropped: no problem.'),
            gap('data', 'Who may export is open', 'Who may export?'),
        ],
    ];
}

/**
 * One gap as the check returns it.
 *
 * @return array<string, string>
 */
function gap(string $criterion, string $problem, string $question = '', string $suggestion = '', string $kind = 'domain', string $repository = '', string $waitsOn = ''): array
{
    return ['criterion' => $criterion, 'problem' => $problem, 'question' => $question, 'suggestion' => $suggestion, 'kind' => $kind, 'repository' => $repository, 'waits_on' => $waitsOn];
}

it('computes the score, ready and can start from the checklist', function (mixed $criteria, int $score, bool $ready, bool $canStart) {
    [$user, $issue] = readinessTicket();
    fakeReadiness([...notReady(), 'criteria' => $criteria]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($issue->refresh()->readiness)->toMatchArray(['score' => $score, 'ready' => $ready, 'can_start' => $canStart]);
    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page
        ->where('readiness.score', $score)->where('readiness.ready', $ready)->where('readiness.canStart', $canStart));
    $this->actingAs($user)->get("/{$issue->project->key}/board")->assertInertia(fn ($page) => $page
        ->where('issues.0.readinessScore', $score)->where('issues.0.readinessCanStart', $canStart));
})->with([
    'all clear' => [readinessCriteria(), 100, true, true],
    'clear where it applies' => [readinessCriteria('n/a', ['goal' => 'met', 'result' => 'met']), 100, true, true],
    'nothing applies' => [readinessCriteria('n/a'), 100, true, true],
    'open choices only' => [readinessCriteria('met', ['roles' => 'partial', 'errors' => 'partial']), 88, false, true],
    'only error cases missing' => [readinessCriteria('met', ['errors' => 'missing']), 88, false, true],
    'result only partly clear' => [readinessCriteria('met', ['result' => 'partial']), 94, false, true],
    'result partly clear and error cases missing' => [readinessCriteria('met', ['result' => 'partial', 'errors' => 'missing']), 81, false, true],
    'result missing' => [readinessCriteria('met', ['result' => 'missing']), 88, false, false],
    'goal only partly clear' => [readinessCriteria('met', ['goal' => 'partial']), 94, false, false],
    'goal missing' => [readinessCriteria('met', ['goal' => 'missing']), 88, false, false],
    'roles missing' => [readinessCriteria('met', ['roles' => 'missing']), 88, false, false],
    'fields missing' => [readinessCriteria('met', ['data' => 'missing']), 88, false, false],
    'a contradiction' => [readinessCriteria('met', ['consistency' => 'missing']), 88, false, false],
    'too big or resting on what does not exist yet' => [readinessCriteria('met', ['buildable' => 'missing']), 88, false, false],
    'buildable, with what it rests on partly settled' => [readinessCriteria('met', ['buildable' => 'partial']), 94, false, true],
    'unknown ratings count as missing' => [['goal' => 'met', 'result' => 'yes'], 13, false, false],
]);

it('refuses a verdict without a checklist', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(['ready' => true, 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertSessionHasErrors('readiness');

    expect($issue->refresh()->readiness)->toBeNull();
});

it('gives the next check the previous ratings to revise', function () {
    [$user, $issue] = readinessTicket();
    $checker = fakeReadiness(notReady());

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();
    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($checker->tickets[0])->not->toContain('Previous check')
        ->and($checker->tickets[1])->toEndWith("## Previous check of this ticket\n- goal: met\n- result: missing\n- acceptance: met\n- roles: met\n- data: partial\n- errors: met\n- consistency: met\n- buildable: met\n- Missing then: What the PDF should contain\n- Missing then: Who may export is open");
});

it('shows a check from before the score without one', function () {
    [$user, $issue] = readinessTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page->where('readiness.score', null));
});

it('keeps each gap whole, drops one without a known point or a problem, and lists its questions for the rest of the tracker', function () {
    [$user, $issue] = readinessTicket();
    $issue->project->forceFill(['github_repos' => ['https://github.com/Acme/App', 'https://github.com/Acme/Admin']])->save();
    fakeReadiness([...notReady(), 'gaps' => [
        gap('data', ' Which fields the list sends ', ' Which fields does the list send? ', ' Id and name. ', 'technical', ' acme/app '),
        gap('elsewhere', 'Unknown point', 'Dropped?'),
        gap('result', 'The PDF layout must match PB-66', '', 'The PDF uses the PB-66 layout.', 'unsure', 'Acme/Elsewhere'),
        gap('roles', 'Who may export', 'Who may export?', 'Admins only.', 'domain', '', 'not-a-ticket'),
        'not a gap',
    ]]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($issue->refresh()->readiness)->toMatchArray([
        'gaps' => [
            gap('data', 'Which fields the list sends', 'Which fields does the list send?', 'Id and name.', 'technical', 'Acme/App'),
            gap('result', 'The PDF layout must match PB-66', '', 'The PDF uses the PB-66 layout.', ''),
            gap('roles', 'Who may export', 'Who may export?', 'Admins only.'),
        ],
        'missing' => ['Which fields the list sends', 'The PDF layout must match PB-66', 'Who may export'],
        'questions' => ['Which fields does the list send?', 'Who may export?'],
        'suggestions' => ['Id and name.', 'Admins only.'],
        'question_kinds' => ['technical', 'domain'],
        'question_repositories' => ['Acme/App', ''],
        'advice' => ['result' => 'The PDF uses the PB-66 layout.'],
    ]);
    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page
        ->where('readiness.gaps.0.repository', 'Acme/App')
        ->where('readiness.gaps.1.question', '')
        ->where('readiness.questionKinds', ['technical', 'domain']));
});

it('shows a check from before question kinds with empty ones', function () {
    [$user, $issue] = readinessTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => [], 'questions' => ['Who may export?', 'Which format?'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page
        ->where('readiness.questionKinds', ['', ''])
        ->where('readiness.questionRepositories', ['', '']));
});

it('offers the text to add of a gap without a question as advice, only for points that are not met', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness([...notReady(), 'gaps' => [
        gap('goal', 'Met already', '', 'Not needed, it is met.'),
        gap('result', 'The lanes', '', ' The PDF lists every card per lane. '),
        gap('result', 'A second one', '', 'Only the first per point is offered.'),
        gap('data', 'Columns', 'Which columns?', 'Asked, so not advice.'),
    ]]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($issue->refresh()->readiness['advice'])->toBe(['result' => 'The PDF lists every card per lane.']);
    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page
        ->where('readiness.advice', ['result' => 'The PDF lists every card per lane.']));
});

it('stores no gaps when the check sends none', function (mixed $gaps) {
    [$user, $issue] = readinessTicket();
    fakeReadiness([...notReady(), 'gaps' => $gaps]);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    expect($issue->refresh()->readiness)->toMatchArray(['gaps' => [], 'missing' => [], 'questions' => [], 'advice' => []]);
})->with(['missing' => [null], 'not a list' => ['text']]);

it('sends advice as an object, empty for a check from before advice existed', function () {
    [$user, $issue] = readinessTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    // An empty list would reach the page as [], which reads no advice by key the same but is the wrong shape.
    $page = $this->actingAs($user)->get("/issues/{$issue->identifier}")->viewData('page');

    expect(json_encode($page['props']['readiness']['advice']))->toBe('{}');
});

it('shows a check from before suggestions existed with empty ones', function () {
    [$user, $issue] = readinessTicket();
    $issue->forceFill(['readiness' => [
        'ready' => false, 'summary' => 'Unclear.', 'missing' => [], 'questions' => ['Who may export?', 'Which format?'],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();

    $this->actingAs($user)->get("/issues/{$issue->identifier}")->assertInertia(fn ($page) => $page
        ->where('readiness.suggestions', ['', '']));
});

it('stores the verdict with what it read and logs it on the timeline', function () {
    [$user, $issue] = readinessTicket();
    $checker = fakeReadiness(notReady());

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertRedirect();

    $issue->refresh();
    expect($issue->readiness)->toMatchArray([
        'ready' => false,
        'summary' => 'The layout of the PDF is not described.',
        'missing' => ['What the PDF should contain', 'Who may export is open'],
        'questions' => ['Which columns go in the PDF?', 'Who may export?'],
        'checked_by' => $user->id,
        'posted' => false,
        'fingerprint' => $issue->readinessFingerprint(),
    ])
        ->and($issue->activities()->where('type', 'readiness_checked')->sole()->data)->toBe(['ready' => false])
        ->and($checker->tickets[0])->toContain('Export the board to PDF')->toContain('Add an export button.');
});

it('sends the parent epic and the comments along', function () {
    [$user, $issue, $project] = readinessTicket();
    $epic = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Reporting', 'description' => 'Everything about reports.']);
    $issue->forceFill(['parent_id' => $epic->id])->save();
    $issue->comments()->create(['user_id' => $user->id, 'body' => 'A4, landscape.']);
    $checker = fakeReadiness(notReady());

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness");

    expect($checker->tickets[0])
        ->toContain('Parent epic: Reporting')
        ->toContain('Everything about reports.')
        ->toContain('A4, landscape.')
        ->toContain($user->name);
});

it('keeps the old verdict and shows an error when Claude fails', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(new ReadinessCheckFailed('api_error'));

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertSessionHasErrors('readiness');

    expect($issue->refresh()->readiness)->toBeNull();
});

it('treats an answer without a verdict as a failure', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(['summary' => 'Looks fine']);

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertSessionHasErrors('readiness');

    expect($issue->refresh()->readiness)->toBeNull();
});

it('refuses users who cannot edit the ticket', function () {
    [, $issue, $project] = readinessTicket();
    $checker = fakeReadiness(notReady());
    $reader = member($project, ProjectLevel::Read);

    $this->actingAs($reader)->post("/issues/{$issue->identifier}/readiness")->assertForbidden();

    expect($checker->tickets)->toBe([]);
});

it('refuses when the organization has Claude switched off', function () {
    [$user, $issue, $project] = readinessTicket();
    $project->organization->forceFill(['ai_drafting_enabled' => false])->save();
    $checker = fakeReadiness(notReady());

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertForbidden();

    expect($checker->tickets)->toBe([]);
});

it('refuses when the server has no API key', function () {
    [$user, $issue] = readinessTicket();
    config()->set('services.anthropic.key', '');
    $checker = fakeReadiness(notReady());

    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness")->assertForbidden();

    expect($checker->tickets)->toBe([]);
});

it('shows the verdict on the ticket page and marks it stale after an edit', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(notReady());
    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness");

    $this->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('canCheckReadiness', true)
        ->where('readiness.ready', false)
        ->where('readiness.questions', ['Which columns go in the PDF?', 'Who may export?'])
        ->where('readiness.checkedBy', $user->name)
        ->where('readiness.stale', false));

    $issue->update(['description' => 'Add an export button. Landscape A4.']);

    $this->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.stale', true));
});

it('posts the questions as one comment, once, without making the check stale', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(notReady());
    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness");

    $this->post("/issues/{$issue->identifier}/readiness/comment")->assertRedirect();
    $this->post("/issues/{$issue->identifier}/readiness/comment")->assertRedirect();

    $comment = $issue->comments()->sole();
    expect($comment->user_id)->toBe($user->id)
        ->and($comment->body)->toContain('- Which columns go in the PDF?')->toContain('- Who may export?')
        ->and($issue->refresh()->readiness['posted'])->toBeTrue();

    $this->get("/issues/{$issue->identifier}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness.stale', false)
        ->where('readiness.posted', true));
});

it('posts nothing when the check had no questions', function () {
    [$user, $issue] = readinessTicket();
    fakeReadiness(['criteria' => readinessCriteria(), 'summary' => 'Clear enough.', 'missing' => [], 'questions' => []]);
    $this->actingAs($user)->post("/issues/{$issue->identifier}/readiness");

    $this->post("/issues/{$issue->identifier}/readiness/comment")->assertRedirect();

    expect($issue->comments()->count())->toBe(0);
});

it('never checks an epic: not by hand, not on its own, and it shows no older check', function () {
    [$user, $epic, $project] = readinessTicket();
    $project->forceFill(['readiness_auto' => true])->save();
    Issue::factory()->create(['project_id' => $project->id, 'parent_id' => $epic->id]);
    $epic->forceFill(['readiness' => [
        'ready' => true, 'can_start' => true, 'score' => 90, 'summary' => 'Old.', 'missing' => [], 'questions' => [],
        'fingerprint' => 'old', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]])->saveQuietly();
    $checker = fakeReadiness(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);
    Queue::fake();

    $this->actingAs($user)->post("/issues/{$epic->identifier}/readiness")
        ->assertSessionHasErrors(['readiness' => 'An epic is not checked: check its sub-issues.']);
    $epic->refresh()->update(['description' => 'Split into parts.']);

    expect($checker->tickets)->toBe([])
        ->and($epic->refresh()->readiness['summary'])->toBe('Old.');
    Queue::assertNotPushed(CheckIssueReadinessJob::class, fn (CheckIssueReadinessJob $job) => $job->issue->is($epic));
    $this->actingAs($user)->get("/issues/{$epic->identifier}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('readiness', null)
        ->where('canCheckReadiness', false));
    $this->actingAs($user)->get("/{$project->key}/board")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('issues', fn ($issues) => collect($issues)->firstWhere('identifier', $epic->identifier)['readinessScore'] === null
            && collect($issues)->firstWhere('identifier', $epic->identifier)['ready'] === null));
});

it('runs the queued check of a ticket that became an epic meanwhile not at all', function () {
    [, $epic, $project] = readinessTicket();
    $project->forceFill(['readiness_auto' => true])->save();
    Issue::factory()->create(['project_id' => $project->id, 'parent_id' => $epic->id]);
    $checker = fakeReadiness(['criteria' => readinessCriteria(), 'summary' => 'Clear.', 'missing' => [], 'questions' => []]);

    (new CheckIssueReadinessJob($epic, 0))->handle(app(CheckIssueReadinessAction::class), app(Integrations::class));

    expect($checker->tickets)->toBe([])
        ->and($epic->refresh()->readiness)->toBeNull();
});
