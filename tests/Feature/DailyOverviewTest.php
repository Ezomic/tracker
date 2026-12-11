<?php

declare(strict_types=1);

use App\Enums\IssueStatus;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Mail\DailyOverviewMail;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * A project with Claude on, its owner, and a ticket with two questions and one gap without.
 *
 * @return array{0: User, 1: Project, 2: Issue}
 */
function overviewProject(string $key = 'OVR'): array
{
    config()->set('services.anthropic.key', 'test-key');
    [$organization, $user] = organizationWith(OrganizationRole::Owner);
    $organization->forceFill(['ai_drafting_enabled' => true])->save();
    $project = projectInOrganization($organization, $user, ['key' => $key, 'name' => 'Overview', 'claude_enabled' => true]);
    $gap = fn (string $question): array => ['criterion' => 'roles', 'problem' => 'p', 'question' => $question, 'suggestion' => '', 'kind' => 'domain', 'repository' => '', 'waits_on' => ''];
    $issue = Issue::factory()->create(['project_id' => $project->id, 'title' => 'Export', 'readiness' => [
        'ready' => false, 'summary' => 's', 'missing' => [], 'questions' => [], 'gaps' => [$gap('Who?'), $gap('What?'), $gap('')],
        'fingerprint' => 'x', 'checked_at' => now()->toIso8601String(), 'checked_by' => null, 'posted' => false,
    ]]);

    return [$user, $project, $issue];
}

it('mails the owner the questions, reviews, starts and failures of the last day', function () {
    Mail::fake();
    [$user, $project, $issue] = overviewProject();
    $review = Issue::factory()->create(['project_id' => $project->id, 'status' => IssueStatus::InReview, 'title' => 'Look at me']);
    $review->recordActivity('agent_started', ['url' => 'u', 'run_id' => 1], $user->id);
    $review->recordActivity('agent_finished', ['url' => 'u', 'run_id' => 1, 'conclusion' => 'failure']);
    $this->travel(-2)->days();
    $issue->recordActivity('agent_started', ['url' => 'u', 'run_id' => 2], $user->id);
    $this->travelBack();

    $this->artisan('overview:daily')->assertSuccessful();

    Mail::assertQueued(DailyOverviewMail::class, function (DailyOverviewMail $mail) use ($user, $issue, $review): bool {
        $html = $mail->render();

        return $mail->hasTo($user->email)
            && $mail->projects[0]['questions'] === [['identifier' => $issue->identifier, 'title' => 'Export', 'count' => 2]]
            && $mail->projects[0]['review'] === [['identifier' => $review->identifier, 'title' => 'Look at me']]
            && $mail->projects[0]['started'] === [$review->identifier]
            && $mail->projects[0]['failed'] === [$review->identifier]
            && $mail->envelope()->subject === '2 tickets wait on you today'
            && str_contains($html, "/issues/{$issue->identifier}?tab=ai")
            && str_contains($html, '2 questions');
    });
});

it('also mails project admins, once per person across projects, and not other members', function () {
    Mail::fake();
    [$owner, $project] = overviewProject();
    $admin = member($project, ProjectLevel::Admin);
    $writer = member($project, ProjectLevel::Write);

    $this->artisan('overview:daily')->assertSuccessful();

    Mail::assertQueuedCount(2);
    Mail::assertQueued(DailyOverviewMail::class, fn (DailyOverviewMail $mail): bool => $mail->hasTo($admin->email));
    Mail::assertNotQueued(DailyOverviewMail::class, fn (DailyOverviewMail $mail): bool => $mail->hasTo($writer->email));
});

it('sends nothing when nothing waits and nothing happened, or Claude is off', function () {
    Mail::fake();
    [, $project, $issue] = overviewProject();
    $issue->forceFill(['readiness' => null])->save();

    $this->artisan('overview:daily')->assertSuccessful();
    Mail::assertNothingQueued();

    [, $other] = overviewProject('OTH');
    $other->forceFill(['claude_enabled' => false])->save();
    $this->artisan('overview:daily')->assertSuccessful();
    Mail::assertNothingQueued();
});
