<?php

declare(strict_types=1);

namespace App\Services\AzureDevOps;

use App\Enums\IssueStatus;
use App\Models\AzureSync;
use App\Models\Issue;
use Illuminate\Support\Str;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * The synced fields of an issue in Azure's terms, and the snapshot both sides
 * agreed on at the last sync. A side changed a field when its value differs
 * from the snapshot.
 *
 * @phpstan-type Snapshot array{title: string, description: string|null, description_hash: string|null, state: string, parent: int|null, board: string}
 */
final class AzureFields
{
    /** Compared in this order; the parent is linked separately. */
    public const array COMPARED = ['title', 'description', 'state', 'board'];

    public static function state(IssueStatus $status): string
    {
        return match ($status) {
            IssueStatus::Backlog => 'To Do',
            IssueStatus::InProgress, IssueStatus::InReview => 'Doing',
            IssueStatus::Done => 'Done',
        };
    }

    /**
     * The issue's values, with its parent as an Azure id. A parent that is
     * not in Azure yet counts as a change of its own.
     *
     * @return array{title: string, description: string|null, state: string, parent: int|string|null, board: string|null}
     */
    public static function tracker(Issue $issue, ?Issue $parent): array
    {
        return [
            'title' => $issue->title,
            'description' => self::normalize($issue->description),
            'state' => self::state($issue->status),
            'parent' => $parent === null ? null : ($parent->external_ref !== null && $parent->source === AzureSync::SOURCE ? (int) $parent->external_ref : "new:{$parent->id}"),
            'board' => $issue->azure_board,
        ];
    }

    /**
     * Azure's current values, the description as Markdown.
     *
     * @return array{title: string, description: string|null, state: string, board: string}
     */
    public static function azure(AzureWorkItem $item, string $board): array
    {
        return [
            'title' => $item->title,
            'description' => self::markdown($item->description),
            'state' => $item->state,
            'board' => $board,
        ];
    }

    /**
     * @param  Snapshot  $snapshot
     */
    public static function azureChanged(string $field, AzureWorkItem $item, string $board, array $snapshot): bool
    {
        return match ($field) {
            'description' => self::hash($item->description) !== $snapshot['description_hash'],
            default => self::azure($item, $board)[$field] !== $snapshot[$field],
        };
    }

    /**
     * @return Snapshot
     */
    public static function snapshot(AzureWorkItem $item, string $board, ?string $markdown, ?int $parent): array
    {
        return [
            'title' => $item->title,
            'description' => self::normalize($markdown),
            'description_hash' => self::hash($item->description),
            'state' => $item->state,
            'parent' => $parent,
            'board' => $board,
        ];
    }

    public static function markdown(?string $html): ?string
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

        return self::normalize(str_replace("\u{00A0}", ' ', $converter->convert($html)));
    }

    public static function html(?string $markdown): string
    {
        return $markdown === null ? '' : Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }

    private static function hash(?string $html): ?string
    {
        return $html === null ? null : sha1($html);
    }

    /** Azure pads descriptions with empty lines; an empty one is none. */
    private static function normalize(?string $markdown): ?string
    {
        if ($markdown === null) {
            return null;
        }

        $markdown = trim((string) preg_replace(['/[ \t]+\n/', '/\n{3,}/'], ["\n", "\n\n"], str_replace("\r\n", "\n", $markdown)));

        return $markdown === '' ? null : $markdown;
    }
}
