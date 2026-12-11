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

type ScoreFields = StartFields & Pick<BoardIssue, 'readinessScore'>;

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

// Startable cards first, then the ones waiting on an answer from the writer,
// then the ones the question does not apply to, and blocked ones last: those
// can only move once another ticket does.
const START_ORDER: Record<string, number> = {
    start: 0,
    info: 1,
    none: 2,
    blocked: 3,
};

/** Cards in start order; the lane's own order holds within each group. */
export function byStartStatus<T extends StartFields>(issues: T[]): T[] {
    const rank = (issue: T): number =>
        START_ORDER[startStatus(issue) ?? 'none'];

    return issues
        .map((issue, index) => ({ issue, index }))
        .sort((a, b) => rank(a.issue) - rank(b.issue) || a.index - b.index)
        .map(({ issue }) => issue);
}

/**
 * The first lane: the highest readiness score first, cards without a score
 * (never checked, or checked before scores) last. Equal scores keep the start
 * order, then the lane's own order.
 */
export function byReadinessScore<T extends ScoreFields>(issues: T[]): T[] {
    const score = (issue: T): number => issue.readinessScore ?? -1;

    return byStartStatus(issues)
        .map((issue, index) => ({ issue, index }))
        .sort((a, b) => score(b.issue) - score(a.issue) || a.index - b.index)
        .map(({ issue }) => issue);
}

/** Dimmed on the board: nothing to start there yet. */
export function cannotStart(issue: StartFields): boolean {
    const status = startStatus(issue);

    return status === 'blocked' || status === 'info';
}
