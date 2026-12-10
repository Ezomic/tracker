<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\User;
use App\Models\WorkflowState;
use App\Services\GitHub\AgentRunFailed;
use App\Services\GitHub\GitHubActionsClient;
use App\Support\AgentPlan;
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class StartAgentRunAction
{
    /** One run per ticket and repository in this window, so a double click starts one. */
    public const int LOCK_SECONDS = 600;

    /** Workflow inputs have no documented size limit; stay well inside the request's. */
    private const int TICKET_MAX = 50000;

    /** The most of the ticket input the changes this run builds on may take, all together. */
    private const int UPSTREAM_MAX = 20000;

    public function __construct(
        private readonly GitHubActionsClient $github,
        private readonly MoveIssueToStateAction $move = new MoveIssueToStateAction,
        private readonly ResolveWorkflowStateAction $resolve = new ResolveWorkflowStateAction,
        private readonly AddCommentAction $comment = new AddCommentAction(new WatchIssueAction),
    ) {}

    /**
     * Start Claude on the ticket in the project's repository. It works on the
     * ticket's branch and opens a draft pull request, which the pull request
     * webhook then links back here.
     *
     * A next step of a ticket built in several repositories passes $startWork,
     * which moves it to in progress from wherever it is, as a start from the
     * backlog does, so a run that ends without a pull request moves it back.
     *
     * $context is what the person starting the run adds. It closes the ticket
     * text, so it is never cut off, and once the run has started it is kept
     * as their comment, so the ticket's later runs see it too.
     *
     * $branch and $base start a later part of a split ticket on its own
     * branch, made from the branch of the part before ($base), so every part
     * gets its own pull request without waiting for the one before to merge.
     *
     * @throws AgentRunFailed
     */
    public function handle(Issue $issue, User $user, string $repository, bool $startWork = false, ?string $context = null, ?string $branch = null, ?string $base = null): string
    {
        if (! Cache::add(self::lockKey($issue, $repository), true, self::LOCK_SECONDS)) {
            throw new AgentRunFailed('busy');
        }

        try {
            [$identifier, $ticketBranch] = self::names($issue);
            $branch ??= $ticketBranch;
            $run = $this->github->dispatch($repository, array_filter([
                'identifier' => $identifier,
                'branch' => $branch,
                'base' => $base,
                'ticket' => $this->input($issue, $user, $repository, $context),
            ], fn (?string $value): bool => $value !== null));
        } catch (AgentRunFailed $failed) {
            self::release($issue, $repository);

            throw $failed;
        }

        $moved = $startWork || $issue->status === IssueStatus::Backlog;

        if ($moved) {
            $this->startWork($issue);
        }

        // The run id and repository let the run's end find this ticket again
        // (FinishAgentRunAction); moved says whether that may move it back,
        // and the branch is where its next part starts from.
        $issue->recordActivity('agent_started', array_filter([
            'url' => $run->url,
            'run_id' => $run->id,
            'repository' => $run->id === null ? null : strtolower($repository),
            'moved' => $run->id === null ? null : $moved,
            'branch' => $run->id === null ? null : $branch,
        ], fn (mixed $value): bool => $value !== null), $user->id);

        if ($context !== null) {
            $this->keep($issue, $user, $context);
        }

        return $run->url;
    }

    /**
     * Start Claude in every repository of the ticket's plan that can start
     * now: the ones that need no other, side by side. The rest start as the
     * ones they need are built (FinishAgentRunAction). The context goes with
     * the first; the comment it leaves carries it to the others. A later
     * start that fails is noted on the ticket and does not stop the rest.
     *
     * @param  list<string>  $repositories  in plan order, at least one
     * @return string the first run's link
     *
     * @throws AgentRunFailed when the first one cannot start
     */
    public function startPlan(Issue $issue, User $user, array $repositories, ?string $context = null): string
    {
        $url = $this->handle($issue, $user, $repositories[0], context: $context);

        foreach (array_slice($repositories, 1) as $repository) {
            try {
                $this->handle($issue->refresh(), $user, $repository, startWork: true);
            } catch (AgentRunFailed $failed) {
                $issue->recordActivity('agent_next_failed', ['repository' => strtolower($repository), 'reason' => $failed->getMessage()]);
            }
        }

        return $url;
    }

    /** Lets the button start a new run in the repository before the lock runs out. */
    public static function release(Issue $issue, string $repository): void
    {
        Cache::forget(self::lockKey($issue, $repository));
    }

    /**
     * The identifier and branch the agent works under. A ticket synced from
     * Azure Boards goes by its work item there (AB#15, feature/AB15-...), the
     * names repositories that track work in Azure expect and link on.
     *
     * @return array{0: string, 1: string}
     */
    public static function names(Issue $issue): array
    {
        if ($issue->source !== AzureSync::SOURCE || ! ctype_digit((string) $issue->external_ref)) {
            return [$issue->identifier, $issue->branch_name];
        }

        // feature/PB-31-slug becomes feature/AB34-PB31-slug: the work item for Azure, the ticket
        // kept so the pull request title can name it too.
        $ticket = str_replace('-', '', $issue->identifier);
        $branch = preg_replace('#^(feature|fix)/'.preg_quote($issue->identifier, '#').'-#', '$1/AB'.$issue->external_ref.'-'.$ticket.'-', $issue->branch_name);

        return ["AB#{$issue->external_ref}", $branch ?? $issue->branch_name];
    }

    /**
     * Last, as the least needed step once the run is going. The stored check
     * follows the comment, so the ticket does not read as changed since its
     * check and no new check is spent on it.
     */
    private function keep(Issue $issue, User $user, string $context): void
    {
        $this->comment->handle($issue, $user, '**'.__('Context given to Claude\'s run:')."**\n\n{$context}");

        if ($issue->readiness !== null) {
            $issue->forceFill(['readiness' => [...$issue->readiness, 'fingerprint' => $issue->readinessFingerprint()]])->save();
        }
    }

    private function input(Issue $issue, User $user, string $repository, ?string $context): string
    {
        $closing = $this->upstream($issue, $repository)
            .($context === null ? '' : "\n\n## Extra context from {$user->name} for this run\n\nWhere it disagrees with the ticket or the assumed answers above, follow this.\n\n{$context}");

        return mb_substr($this->ticket($issue), 0, self::TICKET_MAX - mb_strlen($closing)).$closing;
    }

    /**
     * What the repositories this one needs already built for the ticket and
     * is not merged yet: the branch, the pull request and the change itself,
     * so this run builds against the real thing (an API's routes and fields)
     * instead of guessing. Merged work is on the default branch already.
     */
    private function upstream(Issue $issue, string $repository): string
    {
        $needs = AgentPlan::needs($issue)[$repository] ?? [];
        $merged = $issue->mergedRepositories();
        $sections = [];
        $room = self::UPSTREAM_MAX;

        foreach ($needs as $need) {
            $branch = AgentPlan::branch($issue, $need);

            if ($branch === null || in_array(strtolower($need), $merged, true)) {
                continue;
            }

            $pullRequest = $issue->pullRequests()->where('repository', strtolower($need))->orderByDesc('id')->value('url');
            $diff = $room > 0 ? $this->github->diff($need, $branch, $room) : null;
            $room -= $diff === null ? 0 : strlen($diff);

            $sections[] = "### {$need}\n\nBranch {$branch}".(is_string($pullRequest) ? ", pull request {$pullRequest}" : '').', not merged yet.'
                .($diff === null ? '' : "\n\n```diff\n{$diff}\n```");
        }

        return $sections === [] ? '' : "\n\n## Built first in other repositories\n\nThis repository builds on the change below, made for this ticket in another repository. It is not merged yet, so it is not on the default branch there: build against it as it is here. Where it is cut off, follow its names and shapes.\n\n".implode("\n\n", $sections);
    }

    /**
     * The ticket, plus the readiness check's open questions with the answer it
     * suggested, so the agent can start on a ticket that is not fully settled
     * and say in its pull request which answers it assumed.
     */
    private function ticket(Issue $issue): string
    {
        $text = TicketText::for($issue);
        $questions = $issue->readiness['questions'] ?? [];

        if ($questions === []) {
            return $text;
        }

        $lines = [];

        foreach ($questions as $index => $question) {
            $suggestion = $issue->readiness['suggestions'][$index] ?? '';
            $lines[] = "- **{$question}** ".($suggestion !== '' ? $suggestion : '(no assumption: ask this in the pull request)');
        }

        return $text."\n\n## Assumed answers to open questions\n\n".implode("\n", $lines);
    }

    /**
     * Through the lane when the project has one, so the board column and the
     * status move together, as the pull request webhook does.
     */
    private function startWork(Issue $issue): void
    {
        $state = $this->resolve->handle($issue->project, IssueStatus::InProgress);

        if ($state instanceof WorkflowState) {
            $this->move->handle($issue, $state);

            return;
        }

        $issue->forceFill(['status' => IssueStatus::InProgress])->save();
    }

    private static function lockKey(Issue $issue, string $repository): string
    {
        return "agent-run:{$issue->id}:".strtolower($repository);
    }
}
