<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Issue;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Decisions sections of other tickets in the same project, so a check or
 * a rewrite can see what they fixed (a type or radius scale, a palette) and
 * notice when this ticket gives a value that does not fit. Only that section
 * of each ticket, a few tickets, each cut short: enough to compare against,
 * small enough not to crowd out the ticket itself.
 */
final class OtherTicketDecisions
{
    private const int LIMIT = 6;

    /** How many recently changed tickets to look through for a Decisions section. */
    private const int CANDIDATES = 100;

    private const int MAX_CHARS = 1200;

    /** A heading named Decisions (Beslissingen in Dutch), at any level. */
    private const string HEADING = '/^(#{1,6})[ \t]*(?:Decisions|Beslissingen)[ \t]*:?[ \t]*$/iu';

    /** The opening or closing line of a fenced code block. */
    private const string FENCE = '/^[ \t]*(?:```|~~~)/';

    /** A size in px, rem or pt, a radius, or a hex colour (a short one needs a letter, so #337 stays a pull request): a decision that may fix a scale or palette. */
    private const string DESIGN_VALUE = '/\d\s?(?:px|rem|pt)\b|\bradi(?:us|i)\b|#[0-9a-f]{6}\b|#(?=\d*[a-f])[0-9a-f]{3}\b/iu';

    public const string TITLE = '## Decisions in other tickets of this project';

    /**
     * The section, or null when no other ticket in the project has decisions.
     * Tickets this one links to or names come first, then those whose
     * decisions hold design values (a scale or palette applies to every
     * ticket, wherever it was decided), then those under the same epic, then
     * the most recently changed.
     */
    public static function section(Issue $issue): ?string
    {
        return self::render(self::blocks($issue));
    }

    /**
     * The picked tickets' decisions, in the order shown, by identifier.
     *
     * @return array<string, string>
     */
    public static function blocks(Issue $issue): array
    {
        $related = array_map(fn (array $item): int => $item['issue']->id, RelatedTickets::for($issue));
        $found = [];

        foreach (self::candidates($issue, $related) as $other) {
            $decisions = self::decisions((string) $other->description);

            if ($decisions !== null) {
                $found[] = ['issue' => $other, 'decisions' => $decisions, 'rank' => self::rank($issue, $other, $decisions, $related)];
            }
        }

        // usort is stable: within a rank the most recently changed stays first.
        usort($found, fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        $blocks = [];

        foreach (array_slice($found, 0, self::LIMIT) as $item) {
            $blocks[$item['issue']->identifier] = "### {$item['issue']->identifier} {$item['issue']->title} ({$item['issue']->status->value})\n\n{$item['decisions']}";
        }

        return $blocks;
    }

    /**
     * The section for the given blocks, or null when there are none.
     *
     * @param  array<string, string>  $blocks
     */
    public static function render(array $blocks): ?string
    {

        return $blocks === [] ? null : self::TITLE."\n\n".implode("\n\n", $blocks);
    }

    /**
     * Whether decisions name a size, radius or colour.
     */
    public static function holdsDesignValues(string $decisions): bool
    {
        return preg_match(self::DESIGN_VALUE, $decisions) === 1;
    }

    /**
     * The text under the Decisions heading, up to the next heading of the
     * same or a higher level, cut to size; null when there is none.
     */
    public static function decisions(string $description): ?string
    {
        // Text from Azure DevOps or a Windows browser can end lines in \r\n, which $ in the heading does not match.
        $description = str_replace("\r\n", "\n", $description);

        $level = null;
        $fenced = false;
        $kept = [];

        foreach (explode("\n", $description) as $line) {
            // A line starting with # inside a code block is code, not a heading.
            if (preg_match(self::FENCE, $line) === 1) {
                $fenced = ! $fenced;
            } elseif (! $fenced && $level === null) {
                $level = preg_match(self::HEADING, $line, $heading) === 1 ? strlen($heading[1]) : null;

                continue;
            } elseif (! $fenced && preg_match('/^(#{1,6})[ \t]/', $line, $heading) === 1 && strlen($heading[1]) <= $level) {
                break;
            }

            if ($level !== null) {
                $kept[] = $line;
            }
        }

        $text = trim(implode("\n", $kept));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > self::MAX_CHARS ? rtrim(mb_substr($text, 0, self::MAX_CHARS)).' …' : $text;
    }

    /**
     * @param  list<int>  $related
     */
    private static function rank(Issue $issue, Issue $other, string $decisions, array $related): int
    {
        return match (true) {
            in_array($other->id, $related, true) => 0,
            self::holdsDesignValues($decisions) => 1,
            $issue->parent_id !== null && $other->parent_id === $issue->parent_id => 2,
            default => 3,
        };
    }

    /**
     * The related tickets, then the most recently changed, each once.
     *
     * @param  list<int>  $related
     * @return Collection<int, Issue>
     */
    private static function candidates(Issue $issue, array $related): Collection
    {
        return self::withDecisions($issue)->whereIn('id', $related)->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->concat(self::withDecisions($issue)->orderByDesc('updated_at')->orderByDesc('id')->limit(self::CANDIDATES)->get())
            ->unique('id')
            ->values();
    }

    /**
     * @return Builder<Issue>
     */
    private static function withDecisions(Issue $issue): Builder
    {
        $query = Issue::query()
            ->where('project_id', $issue->project_id)
            ->whereKeyNot($issue->id)
            ->notArchived()
            ->where(fn (Builder $query) => $query
                ->where('description', 'like', '%Decisions%')
                ->orWhere('description', 'like', '%Beslissingen%'));

        // The verdict and draft are shown to whoever sees this ticket. A member
        // who sees only their own issues may be among them as its owner or
        // assignee, so only tickets that member may see are quoted.
        foreach (self::restrictedViewers($issue) as $viewer) {
            $query->visibleTo($viewer);
        }

        return $query;
    }

    /**
     * The ticket's owner and assignee that see only their own issues in its project.
     *
     * @return list<User>
     */
    private static function restrictedViewers(Issue $issue): array
    {
        $ids = array_unique(array_filter([$issue->owner_id, $issue->assignee_id]));

        return array_values(User::query()->whereKey($ids)->get()
            ->filter(fn (User $user): bool => $issue->project->restrictsToOwnIssues($user))
            ->all());
    }
}
