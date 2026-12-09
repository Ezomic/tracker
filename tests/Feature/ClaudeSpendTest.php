<?php

declare(strict_types=1);

use App\Actions\RecordClaudeUsageAction;
use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Models\ClaudeUsage;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Project;
use App\Services\Readiness\ClaudeReadinessChecker;
use App\Services\Readiness\ReadinessCheckFailed;
use App\Support\ClaudePricing;
use App\Support\ClaudeUsageTag;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Inertia\Testing\AssertableInertia;

function spendOrganization(): array
{
    [$organization, $owner] = organizationWith(OrganizationRole::Owner);
    $alpha = projectInOrganization($organization, $owner, ['key' => 'ALPHA', 'name' => 'Alpha']);
    $beta = projectInOrganization($organization, $owner, ['key' => 'BETA', 'name' => 'Beta']);

    return [$organization, $owner, $alpha, $beta];
}

function recordCall(Project $project, string $feature, string $model, int $in, int $out): void
{
    app(RecordClaudeUsageAction::class)->handle(ClaudeUsageTag::for($feature, $project), $model, $in, $out);
}

it('prices calls per model in billionths of a dollar', function () {
    expect(ClaudePricing::costNanos('claude-opus-5-5', 1_000_000, 1_000_000))->toBe(24_000_000_000)
        ->and(ClaudePricing::costNanos('claude-haiku-5-5', 2000, 500))->toBe(450_000)
        ->and(ClaudePricing::costNanos('claude-opus-5-5-20270101', 1, 0))->toBe(4000)
        ->and(ClaudePricing::costNanos('claude-unknown', 1, 1))->toBe(24000);
});

it('records a call with its project, organization and feature, even when Claude refused', function () {
    [$organization, , $alpha] = spendOrganization();
    config()->set('services.anthropic.key', 'sk-test');
    config()->set('services.anthropic.readiness_model', 'claude-haiku-5-5');
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => [], 'stop_reason' => 'refusal', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
    ]))]));

    expect(fn () => (new ClaudeReadinessChecker(new Guzzle(['handler' => $stack])))->check('# T', ClaudeUsageTag::for(ClaudeUsageTag::READINESS, $alpha)))
        ->toThrow(ReadinessCheckFailed::class);

    expect(ClaudeUsage::query()->sole()->only(['organization_id', 'project_id', 'feature', 'model', 'input_tokens', 'output_tokens', 'cost_nanos']))->toBe([
        'organization_id' => $organization->id,
        'project_id' => $alpha->id,
        'feature' => 'readiness',
        'model' => 'claude-haiku-5-5',
        'input_tokens' => 1000,
        'output_tokens' => 200,
        'cost_nanos' => 200_000,
    ]);
});

it('shows owners this month, the total, and each project by this month with a split per feature', function () {
    [, $owner, $alpha, $beta] = spendOrganization();
    $this->travelTo(now()->subMonth());
    recordCall($beta, ClaudeUsageTag::NOTES, 'claude-opus-5-5', 1_000_000, 0);
    $this->travelBack();
    recordCall($alpha, ClaudeUsageTag::READINESS, 'claude-haiku-5-5', 1_000_000, 0);
    recordCall($alpha, ClaudeUsageTag::IMPROVE, 'claude-opus-5-5', 500_000, 0);
    recordCall($beta, ClaudeUsageTag::DRAFTING, 'claude-opus-5-5', 0, 10);
    Issue::factory()->create(['project_id' => $alpha->id])->recordActivity('agent_started', ['url' => 'x'], $owner->id);

    $this->actingAs($owner)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('claudeSpend.month', 2.1002)
        ->where('claudeSpend.total', 6.1002)
        ->where('claudeSpend.agentRuns', 1)
        ->where('claudeSpend.projects.0.key', 'ALPHA')
        ->where('claudeSpend.projects.0.month', 2.1)
        ->where('claudeSpend.projects.0.features', ['improve' => 2, 'readiness' => 0.1])
        ->where('claudeSpend.projects.1.key', 'BETA')
        ->where('claudeSpend.projects.1.month', 0.0002)
        ->where('claudeSpend.projects.1.total', 4.0002));
});

it('keeps other organizations\' spend out', function () {
    [, $owner, $alpha] = spendOrganization();
    recordCall($alpha, ClaudeUsageTag::READINESS, 'claude-opus-5-5', 1_000_000, 0);
    $other = Project::factory()->create(['organization_id' => Organization::factory()->create()->id]);
    recordCall($other, ClaudeUsageTag::READINESS, 'claude-opus-5-5', 1_000_000, 0);

    $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('claudeSpend.total', 4)
        ->has('claudeSpend.projects', 1));
});

it('hides the card from members who do not manage the organization', function () {
    [$organization, , $alpha] = spendOrganization();
    $member = member($alpha, ProjectLevel::Admin);
    $organization->members()->attach($member->id, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($member)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('claudeSpend', null));
});
