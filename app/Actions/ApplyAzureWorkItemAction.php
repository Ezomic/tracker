<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\IssueStatus;
use App\Enums\IssueType;
use App\Models\AzureSync;
use App\Models\Issue;
use App\Models\Project;
use App\Models\WorkflowState;
use App\Services\AzureDevOps\AzureWorkItem;
use Illuminate\Support\Facades\DB;
use League\HTMLToMarkdown\HtmlConverter;

class ApplyAzureWorkItemAction
{
    public function __construct(
        private readonly CreateIssueAction $create,
        private readonly ResolveWorkflowStateAction $resolve,
        private readonly MoveIssueToStateAction $move,
    ) {}

    /**
     * Create or update the issue mirroring a work item. Its parent is linked
     * separately, once every item of the run exists.
     */
    public function handle(Project $project, AzureWorkItem $item, string $board, ?Issue $issue): Issue
    {
        return DB::transaction(function () use ($project, $item, $board, $issue): Issue {
            $description = $this->markdown($item->description);

            $issue ??= $this->create->handle(
                project: $project,
                title: $item->title,
                type: IssueType::Feature,
                description: $description,
                source: AzureSync::SOURCE,
                externalRef: (string) $item->id,
            );

            $issue->forceFill([
                'title' => $item->title,
                'description' => $description,
                'azure_board' => $board,
                'azure_rev' => $item->rev,
            ])->save();

            $this->moveTo($issue, $item->state);

            return $issue;
        });
    }

    /**
     * Doing covers both in progress and in review, so an issue in review stays
     * there while Azure says Doing.
     */
    private function moveTo(Issue $issue, string $state): void
    {
        $status = match ($state) {
            'To Do' => IssueStatus::Backlog,
            'Doing' => IssueStatus::InProgress,
            'Done' => IssueStatus::Done,
            default => null,
        };

        if ($status === null
            || $status === $issue->status
            || ($status === IssueStatus::InProgress && $issue->status === IssueStatus::InReview)) {
            return;
        }

        $lane = $this->resolve->handle($issue->project, $status);

        if ($lane instanceof WorkflowState) {
            $this->move->handle($issue, $lane);

            return;
        }

        $issue->forceFill([
            'status' => $status,
            'closed_at' => $status === IssueStatus::Done ? now() : null,
        ])->save();
    }

    private function markdown(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $converter = new HtmlConverter([
            'strip_tags' => true,
            'remove_nodes' => 'script style',
            'header_style' => 'atx',
            'hard_break' => true,
        ]);

        // Azure pads descriptions with empty <div><br></div> lines.
        $markdown = str_replace("\u{00A0}", ' ', $converter->convert($html));
        $markdown = trim((string) preg_replace(['/[ \t]+\n/', '/\n{3,}/'], ["\n", "\n\n"], $markdown));

        return $markdown === '' ? null : $markdown;
    }
}
