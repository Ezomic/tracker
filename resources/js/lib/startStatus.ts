import type { BoardIssue } from '@/types';

/**
 * Whether Claude can be started on a backlog card: 'start' when it can,
 * 'blocked' while a ticket it waits on is not done, 'info' when the last
 * readiness check asks for more. Null where the question does not apply:
 * not in the backlog, archived, an epic, or never checked and not blocked.
 */
export type StartStatus = 'start' | 'blocked' | 'info' | null;

type StartFields = Pick<
    BoardIssue,
    | 'status'
    | 'archivedAt'
    | 'childrenCount'
    | 'ready'
    | 'readinessCanStart'
    | 'blockedBy'
>;

export function startStatus(issue: StartFields): StartStatus {
    if (
        issue.status !== 'backlog' ||
        issue.archivedAt !== null ||
        issue.childrenCount > 0
    ) {
        return null;
    }

    if (issue.blockedBy?.length) {
        return 'blocked';
    }

    if (issue.ready == null) {
        return null;
    }

    return issue.ready || issue.readinessCanStart ? 'start' : 'info';
}

/** Startable cards first; the lane's own order holds within each group. */
export function startableFirst<T extends StartFields>(issues: T[]): T[] {
    return [
        ...issues.filter((issue) => startStatus(issue) === 'start'),
        ...issues.filter((issue) => startStatus(issue) !== 'start'),
    ];
}

/** Dimmed on the board: nothing to start there yet. */
export function cannotStart(issue: StartFields): boolean {
    const status = startStatus(issue);

    return status === 'blocked' || status === 'info';
}
