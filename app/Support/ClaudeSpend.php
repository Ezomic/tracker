<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Activity;
use App\Models\ClaudeUsage;
use App\Models\Organization;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What an organization spent on the Claude API, for the dashboard: this
 * month and since tracking started, per project and per feature. The dev
 * agent runs on a subscription, so it is counted in runs, not dollars.
 */
final class ClaudeSpend
{
    /**
     * @return array{since: string|null, month: float, total: float, agentRuns: int, projects: list<array{key: string|null, name: string|null, color: string|null, month: float, total: float, features: array<array-key, float>}>}
     */
    public static function for(Organization $organization): array
    {
        $monthStart = now()->startOfMonth();
        $usages = fn (): Builder => ClaudeUsage::query()->where('organization_id', $organization->id);

        /** @var Collection<int, ClaudeUsage> $month */
        $month = $usages()->where('created_at', '>=', $monthStart)->get(['project_id', 'feature', 'cost_nanos']);
        $totals = $usages()->get(['project_id', 'cost_nanos'])
            ->groupBy(fn (ClaudeUsage $usage): string => (string) $usage->project_id)
            ->map(fn (Collection $calls): int => Cast::int($calls->sum('cost_nanos')));
        $since = $usages()->min('created_at');

        return [
            'since' => is_string($since) ? CarbonImmutable::parse($since)->toIso8601String() : null,
            'month' => self::dollars(Cast::int($month->sum('cost_nanos'))),
            'total' => self::dollars(Cast::int($totals->sum())),
            'agentRuns' => Activity::query()
                ->where('type', 'agent_started')
                ->where('created_at', '>=', $monthStart)
                ->whereHas('issue.project', fn (Builder $project) => $project->where('organization_id', $organization->id))
                ->count(),
            'projects' => self::projects($month, $totals),
        ];
    }

    /**
     * @param  Collection<int, ClaudeUsage>  $month
     * @param  Collection<array-key, int>  $totals
     * @return list<array{key: string|null, name: string|null, color: string|null, month: float, total: float, features: array<array-key, float>}>
     */
    private static function projects(Collection $month, Collection $totals): array
    {
        $projects = Project::query()->whereIn('id', $totals->keys()->filter())->get(['id', 'key', 'name', 'color'])->keyBy('id');

        return array_values($totals->keys()
            ->map(function (mixed $projectId) use ($month, $totals, $projects): array {
                $project = $projects->get($projectId);
                $mine = $month->filter(fn (ClaudeUsage $usage): bool => (string) $usage->project_id === (string) $projectId);

                return [
                    'key' => $project?->key,
                    'name' => $project?->name,
                    'color' => $project?->color,
                    'month' => self::dollars(Cast::int($mine->sum('cost_nanos'))),
                    'total' => self::dollars(Cast::int($totals->get($projectId))),
                    'features' => $mine->groupBy('feature')
                        ->map(fn (Collection $calls): float => self::dollars(Cast::int($calls->sum('cost_nanos'))))
                        ->sortDesc()
                        ->all(),
                ];
            })
            ->sortByDesc(fn (array $row): array => [$row['month'], $row['total']])
            ->all());
    }

    private static function dollars(int $nanos): float
    {
        return round($nanos / 1_000_000_000, 4);
    }
}
