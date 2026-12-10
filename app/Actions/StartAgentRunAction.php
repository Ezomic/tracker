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
use App\Support\TicketText;
use Illuminate\Support\Facades\Cache;

class StartAgentRunAction
{
    /** One run per ticket in this window, so a double click starts one. */
    public const int LOCK_SECONDS = 600;

    /** Workflow inputs have no documented size limit; stay well inside the request's. */
    private const int TICKET_MAX = 50000;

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
        if (! Cache::add(self::lockKey($issue), true, self::LOCK_SECONDS)) {
            throw new AgentRunFailed('busy');
        }

        try {
            [$identifier, $ticketBranch] = self::names($issue);
            $branch ??= $ticketBranch;
            $run = $this->github->dispatch($repository, array_filter([
                'identifier' => $identifier,
                'branch' => $branch,
                'base' => $base,
                'ticket' => $this->input($issue, $user, $context),
            ], fn (?string $value): bool => $value !== null));
        } catch (AgentRunFailed $failed) {
            self::release($issue);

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

    /** Lets the button start a new run on the ticket before the lock runs out. */
    public static function release(Issue $issue): void
    {
        Cache::forget(self::lockKey($issue));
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

    private function input(Issue $issue, User $user, ?string $context): string
    {
        $closing = $context === null ? '' : "\n\n## Extra context from {$user->name} for this run\n\nWhere it disagrees with the ticket or the assumed answers above, follow this.\n\n{$context}";

        return mb_substr($this->ticket($issue), 0, self::TICKET_MAX - mb_strlen($closing)).$closing;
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

    private static function lockKey(Issue $issue): string
    {
        return "agent-run:{$issue->id}";
    }
}
