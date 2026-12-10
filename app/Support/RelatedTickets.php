<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\IssueRelation;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The tickets a ticket builds on or talks about: the ones it links to and the
 * ones it names by identifier. A readiness check reads their status, so a
 * ticket that waited on one can be checked again once that one is done.
 */
final class RelatedTickets
{
    private const int LIMIT = 20;

    /** A ticket identifier as written in text, such as PB-30. */
    private const string IDENTIFIER = '/\b([A-Z][A-Z0-9]*-\d+)\b/';

    /**
     * Linked and named tickets in the same organization, the link (if any)
     * with each, in identifier order.
     *
     * @return list<array{issue: Issue, relation: IssueRelation|null}>
     */
    public static function for(Issue $issue): array
    {
        $relations = IssueLink::query()
            ->where('issue_id', $issue->id)
            ->pluck('relation', 'related_issue_id')
            ->all();

        $named = self::named(self::text($issue));

        $related = self::inOrganization($issue)
            ->whereKeyNot($issue->id)
            ->where(fn (Builder $query) => $query
                ->whereIn('issues.id', array_keys($relations))
                ->orWhereIn('identifier', $named))
            ->orderBy('identifier')
            ->limit(self::LIMIT)
            ->get();

        return array_values($related->map(fn (Issue $other): array => [
            'issue' => $other,
            'relation' => self::relation($relations[$other->id] ?? null),
        ])->all());
    }

    /**
     * The status of each related ticket, so a check can tell when one moved.
     */
    public static function fingerprint(Issue $issue): string
    {
        return sha1((string) json_encode(array_map(
            fn (array $related): array => [$related['issue']->identifier, $related['issue']->status->value],
            self::for($issue),
        )));
    }

    /**
     * The ticket's related tickets as a closing section for Claude, or null
     * when there are none.
     */
    public static function section(Issue $issue): ?string
    {
        $lines = array_map(function (array $related): string {
            $other = $related['issue'];
            $link = $related['relation'] === null ? '' : ' ('.strtolower($related['relation']->label()).')';

            return "- {$other->identifier} {$other->title}: {$other->status->value}{$link}";
        }, self::for($issue));

        return $lines === [] ? null : "## Related tickets\n\n".implode("\n", $lines);
    }

    /**
     * Open tickets that link to this one or name it, and were checked without
     * coming out ready: a change to this one may change what they can do.
     *
     * @return Collection<int, Issue>
     */
    public static function waitingOn(Issue $issue): Collection
    {
        $linking = IssueLink::query()->where('related_issue_id', $issue->id)->pluck('issue_id')->all();
        $mention = '%'.$issue->identifier.'%';

        return self::inOrganization($issue)
            ->whereKeyNot($issue->id)
            ->whereNull('archived_at')
            ->where('status', '!=', IssueStatus::Done->value)
            ->whereNotNull('readiness')
            ->where(fn (Builder $query) => $query
                ->whereIn('issues.id', $linking)
                ->orWhere('title', 'like', $mention)
                ->orWhere('description', 'like', $mention)
                ->orWhereHas('comments', fn (Builder $comments) => $comments->where('body', 'like', $mention)))
            ->get()
            // LIKE matches PB-3 inside PB-30 too; only a link or a whole identifier counts.
            ->filter(fn (Issue $other): bool => ($other->readiness['ready'] ?? false) === false
                && (in_array($other->id, $linking, true) || in_array($issue->identifier, self::named(self::text($other)), true)))
            ->values();
    }

    /**
     * Everything written on the ticket that can name another one.
     */
    private static function text(Issue $issue): string
    {
        return implode("\n", [
            $issue->title,
            (string) $issue->description,
            ...$issue->comments()->get()->map(fn (Comment $comment): string => $comment->body)->all(),
        ]);
    }

    /**
     * @return list<string>
     */
    private static function named(string $text): array
    {
        preg_match_all(self::IDENTIFIER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return Builder<Issue>
     */
    private static function inOrganization(Issue $issue): Builder
    {
        $organization = Project::query()->whereKey($issue->project_id)->value('organization_id');

        // A project outside any organization only sees itself, never other unfiled projects.
        return $organization === null
            ? Issue::query()->where('project_id', $issue->project_id)
            : Issue::query()->whereIn('project_id', Project::query()->where('organization_id', $organization)->select('id'));
    }

    private static function relation(mixed $value): ?IssueRelation
    {
        return $value instanceof IssueRelation ? $value : IssueRelation::tryFrom(is_string($value) ? $value : '');
    }
}
