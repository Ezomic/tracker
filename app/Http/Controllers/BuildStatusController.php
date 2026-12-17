<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\BuildBadgesAction;
use App\Actions\BuildStatusSnapshotAction;
use App\Models\Issue;
use App\Models\User;
use App\Support\BuildStatus\BuildStatusAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What runs on the CI and agent runners now: the page (it polls itself with
 * a partial reload), and the badges the board shows on the cards.
 *
 * @phpstan-import-type Snapshot from BuildStatusSnapshotAction
 */
class BuildStatusController extends Controller
{
    public function index(Request $request, BuildStatusSnapshotAction $snapshot): Response
    {
        $user = $this->viewer($request);

        return Inertia::render('build/Status', [
            'status' => $this->present($user, $snapshot->handle()),
            'refreshSeconds' => BuildStatusSnapshotAction::FRESH_SECONDS,
        ]);
    }

    public function badges(Request $request, BuildStatusSnapshotAction $snapshot, BuildBadgesAction $badges): JsonResponse
    {
        $user = $this->viewer($request);
        $current = $snapshot->handle();

        return response()->json([
            'fetchedAt' => $current['fetchedAt'],
            'badges' => (object) $badges->handle($user, $current),
        ]);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && BuildStatusAccess::allows($user), 403);

        return $user;
    }

    /**
     * The snapshot without the recent runs, each ticket a link when the
     * person may see it and left out when not.
     *
     * @param  Snapshot  $snapshot
     * @return array<string, mixed>
     */
    private function present(User $user, array $snapshot): array
    {
        $keys = array_values(array_unique(array_filter([
            ...array_map(fn (array $run): ?string => $run['ticket'], $snapshot['runs']),
            ...array_map(fn (array $runner): ?string => $runner['job']['ticket'] ?? null, $snapshot['runners']),
        ])));
        $visible = $keys === [] ? [] : Issue::query()->visibleTo($user)->whereIn('identifier', $keys)->pluck('title', 'identifier')->all();
        $ticket = fn (?string $key): ?array => $key !== null && array_key_exists($key, $visible)
            ? ['key' => $key, 'title' => $visible[$key], 'url' => route('issues.show', ['issue' => $key], false)]
            : null;

        return [
            'available' => $snapshot['available'],
            'fetchedAt' => $snapshot['fetchedAt'],
            'repositories' => $snapshot['repositories'],
            'problems' => $snapshot['problems'],
            'runners' => array_map(fn (array $runner): array => [
                ...$runner,
                'job' => $runner['job'] === null ? null : [...$runner['job'], 'ticket' => $ticket($runner['job']['ticket'])],
            ], $snapshot['runners']),
            'runs' => array_map(fn (array $run): array => [
                ...$run,
                'ticket' => $ticket($run['ticket']),
            ], $snapshot['runs']),
        ];
    }
}
