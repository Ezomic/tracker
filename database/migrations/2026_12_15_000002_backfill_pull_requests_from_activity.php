<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pull requests from before the table, rebuilt from the timeline's "pull
 * request opened/merged" entries. Merged when a merge was recorded; open when
 * the ticket is still open; unknown otherwise, since a pull request closed
 * without merging was never recorded. A fresh or test database has no such
 * entries and does nothing.
 */
return new class extends Migration
{
    private const string URL = '#^https://github\.com/([^/]+/[^/]+)/pull/(\d+)#';

    public function up(): void
    {
        $entries = DB::table('activities')
            ->join('issues', 'issues.id', '=', 'activities.issue_id')
            ->whereIn('activities.type', ['pr_opened', 'pr_merged'])
            ->orderBy('activities.id')
            ->get(['activities.issue_id', 'activities.type', 'activities.data', 'activities.created_at', 'issues.status', 'issues.archived_at']);

        $found = [];

        foreach ($entries as $entry) {
            $data = is_string($entry->data) ? json_decode($entry->data, true) : null;
            $url = is_array($data) && is_string($data['url'] ?? null) ? $data['url'] : null;

            if ($url === null || preg_match(self::URL, $url, $match) !== 1) {
                continue;
            }

            $key = strtolower($match[1]).'#'.$match[2];
            $found[$key] ??= [
                'issue_id' => $entry->issue_id,
                'repository' => strtolower($match[1]),
                'number' => (int) $match[2],
                'url' => $url,
                'merged' => false,
                'open_ticket' => false,
                'created_at' => $entry->created_at,
            ];
            // A pull request that moved to another ticket belongs to the last one, and is judged by it.
            $found[$key]['issue_id'] = $entry->issue_id;
            $found[$key]['open_ticket'] = $entry->status !== 'done' && $entry->archived_at === null;
            $found[$key]['merged'] = $found[$key]['merged'] || $entry->type === 'pr_merged';
        }

        foreach (array_chunk(array_values($found), 200) as $chunk) {
            DB::table('pull_requests')->insertOrIgnore(array_map(fn (array $pr): array => [
                'issue_id' => $pr['issue_id'],
                'repository' => $pr['repository'],
                'number' => $pr['number'],
                'url' => $pr['url'],
                'title' => null,
                'state' => $pr['merged'] ? 'merged' : ($pr['open_ticket'] ? 'open' : null),
                'created_at' => $pr['created_at'],
                'updated_at' => $pr['created_at'],
            ], $chunk));
        }
    }

    public function down(): void
    {
        // The rows came from the timeline, which still has them.
    }
};
