<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PullRequestState;
use App\Models\GithubPullRequestPoll;
use App\Models\Project;
use App\Models\PullRequest;
use App\Services\GitHub\GitHubPullRequestsClient;
use App\Services\GitHub\PullRequestPollFailed;
use App\Support\GithubIssueLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Attach pull requests to tickets for repositories that have no GitHub
 * webhook, by reading their recently updated pull requests. What it reads
 * goes through the webhook's own path, as the event the webhook would have
 * sent, but only for a change against the stored pull request: a repository
 * that has the webhook as well sees no change twice.
 */
class PollGithubPullRequestsAction
{
    /** The first poll of a repository links at most this many pages of its history. */
    public const int FIRST_POLL_PAGES = 5;

    /** Later polls read at most this many pages back to where the last one stopped. */
    public const int LATER_POLL_PAGES = 10;

    /**
     * Changes younger than this are left for the next poll, so the webhook,
     * where there is one, acts on them first.
     */
    public const int SETTLE_SECONDS = 120;

    public function __construct(
        private readonly GitHubPullRequestsClient $github,
        private readonly ApplyGithubPullRequestEventAction $apply,
    ) {}

    public function handle(Project $project): void
    {
        $token = $project->githubReadToken();

        if ($token === null) {
            return;
        }

        foreach (array_unique($project->githubRepoSlugs()) as $repository) {
            $this->poll($project, $repository, $token);
        }
    }

    private function poll(Project $project, string $repository, string $token): void
    {
        $poll = GithubPullRequestPoll::query()->firstOrNew(['project_id' => $project->id, 'repository' => $repository]);
        $first = $poll->polled_until === null;

        try {
            $pullRequests = $this->github->updatedSince(
                $repository,
                $token,
                $first ? null : CarbonImmutable::instance($poll->polled_until),
                $first ? self::FIRST_POLL_PAGES : self::LATER_POLL_PAGES,
            );
        } catch (PullRequestPollFailed $failure) {
            // Logged once when it starts failing or fails for another reason, not on every poll.
            if ($poll->error !== $failure->getMessage()) {
                Log::warning("Could not poll the pull requests of {$repository} for project {$project->key}: {$failure->getMessage()}");
            }

            $poll->fill(['error' => $failure->getMessage()])->save();

            return;
        }

        $settled = now()->subSeconds(self::SETTLE_SECONDS);
        $until = $poll->polled_until === null ? null : CarbonImmutable::instance($poll->polled_until);

        // Oldest first, so a ticket's pull requests are seen in the order they changed.
        foreach (array_reverse($pullRequests) as $pullRequest) {
            $updated = $this->updatedAt($pullRequest);

            if ($updated === null || (! $first && $updated->greaterThan($settled))) {
                continue;
            }

            $payload = $this->payload($repository, $pullRequest);

            if ($this->belongsElsewhere($project, $payload)) {
                continue;
            }

            if ($first || $this->predates($repository, $pullRequest, $poll)) {
                $this->apply->link($payload);
            } elseif (($action = $this->change($repository, $pullRequest)) !== null) {
                $this->apply->handle(['action' => $action] + $payload);
            }

            $until = $until === null || $updated->greaterThan($until) ? $updated : $until;
        }

        if ($poll->error !== null) {
            Log::info("The pull requests of {$repository} for project {$project->key} can be polled again.");
        }

        // A repository with no pull requests yet: start from now, so its first one is acted on.
        $poll->fill(['polled_until' => $until ?? now()->subSeconds(self::SETTLE_SECONDS), 'error' => null])->save();
    }

    /**
     * The ticket the branch names sits in another organization: this
     * project's token must not carry the repository's pull requests there.
     *
     * @param  array<string, mixed>  $payload
     */
    private function belongsElsewhere(Project $project, array $payload): bool
    {
        $issue = GithubIssueLookup::forBranch(data_get($payload, 'pull_request.head.ref'), data_get($payload, 'repository.full_name'));

        if ($issue === null) {
            return true;
        }

        return $project->organization_id === null
            ? $issue->project_id !== $project->id
            : $issue->project->organization_id !== $project->organization_id;
    }

    /**
     * Opened before the repository was first polled but never seen then
     * (beyond the first poll's pages): only linked, so an old merge does not
     * move a ticket today.
     *
     * @param  array<array-key, mixed>  $pullRequest
     */
    private function predates(string $repository, array $pullRequest, GithubPullRequestPoll $poll): bool
    {
        $created = $pullRequest['created_at'] ?? null;

        return $poll->created_at !== null && is_string($created) && CarbonImmutable::parse($created)->lessThan($poll->created_at)
            && ! PullRequest::query()->where('repository', $repository)->where('number', $pullRequest['number'] ?? null)->exists();
    }

    /**
     * The webhook action this pull request's change against the stored one
     * would have come with, or null when nothing changed.
     *
     * @param  array<array-key, mixed>  $pullRequest
     */
    private function change(string $repository, array $pullRequest): ?string
    {
        $now = $this->state($pullRequest);
        $stored = PullRequest::query()->where('repository', $repository)->where('number', $pullRequest['number'] ?? null)->first();

        if ($stored === null) {
            return in_array($now, [PullRequestState::Open, PullRequestState::Draft], true) ? 'opened' : 'closed';
        }

        $was = $stored->state;

        if ($was === null) {
            return 'edited';
        }

        if ($was === $now) {
            return $stored->head_sha !== data_get($pullRequest, 'head.sha') || $stored->title !== ($pullRequest['title'] ?? null)
                ? 'edited'
                : null;
        }

        return match (true) {
            in_array($now, [PullRequestState::Merged, PullRequestState::Closed], true) => 'closed',
            in_array($was, [PullRequestState::Merged, PullRequestState::Closed], true) => 'reopened',
            $now === PullRequestState::Open => 'ready_for_review',
            default => 'converted_to_draft',
        };
    }

    /**
     * @param  array<array-key, mixed>  $pullRequest
     */
    private function state(array $pullRequest): PullRequestState
    {
        if (is_string($pullRequest['merged_at'] ?? null)) {
            return PullRequestState::Merged;
        }

        if (($pullRequest['state'] ?? null) === 'closed') {
            return PullRequestState::Closed;
        }

        return ($pullRequest['draft'] ?? false) === true ? PullRequestState::Draft : PullRequestState::Open;
    }

    /**
     * The pull request as the webhook sends it.
     *
     * @param  array<array-key, mixed>  $pullRequest
     * @return array<string, mixed>
     */
    private function payload(string $repository, array $pullRequest): array
    {
        return [
            'pull_request' => [
                'number' => $pullRequest['number'] ?? null,
                'html_url' => $pullRequest['html_url'] ?? null,
                'title' => $pullRequest['title'] ?? null,
                'body' => $pullRequest['body'] ?? null,
                'state' => $pullRequest['state'] ?? null,
                'draft' => ($pullRequest['draft'] ?? false) === true,
                'merged' => is_string($pullRequest['merged_at'] ?? null),
                'head' => [
                    'ref' => data_get($pullRequest, 'head.ref'),
                    'sha' => data_get($pullRequest, 'head.sha'),
                ],
            ],
            'repository' => ['full_name' => $repository],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $pullRequest
     */
    private function updatedAt(array $pullRequest): ?CarbonImmutable
    {
        $updated = $pullRequest['updated_at'] ?? null;

        return is_string($updated) ? CarbonImmutable::parse($updated) : null;
    }
}
