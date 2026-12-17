export interface BuildTicket {
    key: string;
    title: string;
    url: string;
}

export interface BuildJob {
    id: number;
    runId: number;
    name: string;
    status: string;
    conclusion: string | null;
    runner: string | null;
    url: string;
    createdAt: string | null;
    startedAt: string | null;
}

export interface BuildRun {
    id: number;
    repository: string;
    workflow: string;
    path: string;
    event: string;
    status: string;
    conclusion: string | null;
    branch: string;
    sha: string;
    pullRequests: number[];
    url: string;
    createdAt: string;
    startedAt: string | null;
    ticket: BuildTicket | null;
    jobs: BuildJob[];
}

export interface BusyJob {
    id: number;
    name: string;
    url: string;
    runId: number;
    repository: string;
    workflow: string;
    ticket: BuildTicket | null;
    startedAt: string | null;
}

export interface BuildRunner {
    id: number;
    name: string;
    /** "organization", or the owner/name of the repository it belongs to. */
    scope: string;
    online: boolean;
    busy: boolean;
    labels: string[];
    job: BusyJob | null;
}

export interface BuildProblem {
    source: string;
    problem: string;
    status: number | null;
    /** What the agent token lacks; empty when GitHub failed for another reason. */
    permission: string;
}

export interface BuildStatus {
    available: boolean;
    fetchedAt: string;
    repositories: string[];
    problems: BuildProblem[];
    runners: BuildRunner[];
    runs: BuildRun[];
}

export type BadgeState =
    | 'agent_running'
    | 'agent_queued'
    | 'ci_queued'
    | 'ci_running'
    | 'ci_green'
    | 'ci_failed';

export interface BuildBadge {
    state: BadgeState;
    url: string;
    repository: string;
}

export type RunnerState = 'offline' | 'busy' | 'idle';

export function runnerState(runner: BuildRunner): RunnerState {
    if (!runner.online) {
        return 'offline';
    }

    return runner.busy ? 'busy' : 'idle';
}

/** Whole minutes from then until now, at least 0; null without a time. */
export function minutesSince(
    iso: string | null,
    now: number = Date.now(),
): number | null {
    if (iso === null) {
        return null;
    }

    const then = new Date(iso).getTime();

    return Number.isNaN(then)
        ? null
        : Math.max(0, Math.floor((now - then) / 60000));
}

/** "4 min", "1 h 05 min": short enough for a table cell. */
export function formatMinutes(minutes: number): string {
    if (minutes < 60) {
        return `${minutes} min`;
    }

    const rest = minutes % 60;

    return `${Math.floor(minutes / 60)} h ${String(rest).padStart(2, '0')} min`;
}

/**
 * How long a run has waited (not started yet) or run: a queued run counts
 * from its creation, a running one from its start.
 */
export function runClock(
    run: Pick<BuildRun, 'status' | 'createdAt' | 'startedAt'>,
    now: number = Date.now(),
): { kind: 'waiting' | 'running'; minutes: number | null } {
    if (run.status === 'in_progress') {
        return {
            kind: 'running',
            minutes: minutesSince(run.startedAt ?? run.createdAt, now),
        };
    }

    return { kind: 'waiting', minutes: minutesSince(run.createdAt, now) };
}

/** The branch shown for a run: its pull request when it has one. */
export function runTarget(run: Pick<BuildRun, 'branch' | 'pullRequests'>): {
    branch: string;
    pullRequest: number | null;
} {
    return { branch: run.branch, pullRequest: run.pullRequests[0] ?? null };
}

export function badgeTone(state: BadgeState): string {
    switch (state) {
        case 'agent_running':
        case 'agent_queued':
            return 'border-violet-500/40 bg-violet-500/10 text-violet-700 dark:text-violet-300';
        case 'ci_green':
            return 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300';
        case 'ci_failed':
            return 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300';
        default:
            return 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300';
    }
}

/** Whether the badge shows something still going on (it pulses). */
export function badgeLive(state: BadgeState): boolean {
    return state !== 'ci_green' && state !== 'ci_failed';
}

/** The JSON at a same-origin URL, or null on a network or server failure (the caller tries again later). */
export async function requestJson<T>(url: string): Promise<T | null> {
    try {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        return response.ok ? ((await response.json()) as T) : null;
    } catch {
        return null;
    }
}

/**
 * Call `tick` every `seconds` while the page is visible, and at once when
 * it becomes visible again. Returns the function that stops it.
 */
export function pollWhileVisible(
    tick: () => void,
    seconds: number,
    doc: Document = document,
): () => void {
    const timer = setInterval(() => {
        if (doc.visibilityState === 'visible') {
            tick();
        }
    }, seconds * 1000);
    const onVisible = () => {
        if (doc.visibilityState === 'visible') {
            tick();
        }
    };

    doc.addEventListener('visibilitychange', onVisible);

    return () => {
        clearInterval(timer);
        doc.removeEventListener('visibilitychange', onVisible);
    };
}
