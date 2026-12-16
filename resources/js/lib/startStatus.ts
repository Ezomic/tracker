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

/**
 * The backlog group a lane's card opens, for the label above it; null when
 * it continues the group above or is not in the backlog. The server sends
 * the lane sorted by group (App\Support\BacklogOrder).
 */
export function groupStart(
    lane: Pick<BoardIssue, 'backlogGroup'>[],
    index: number,
): 0 | 1 | 2 | null {
    const group = lane[index]?.backlogGroup ?? null;

    return group !== null && group !== (lane[index - 1]?.backlogGroup ?? null)
        ? group
        : null;
}

/** Dimmed on the board: nothing to start there yet. */
export function cannotStart(issue: StartFields): boolean {
    const status = startStatus(issue);

    return status === 'blocked' || status === 'info';
}
