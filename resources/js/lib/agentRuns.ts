export type AgentRunState =
    'running' | 'success' | 'failure' | 'stopped' | 'ended';

export interface AgentRunSummary {
    url: string;
    /** owner/name, or null for a run started before the tracker kept run ids. */
    repository: string | null;
    startedAt: string;
    /** 'running', or GitHub's conclusion once it ended; null when unknown. */
    state: string | null;
    finishedAt: string | null;
}

/** GitHub's conclusions folded into the few the ticket shows. */
export function agentRunState(state: string | null): AgentRunState | null {
    switch (state) {
        case null:
            return null;
        case 'running':
        case 'success':
            return state;
        case 'failure':
        case 'timed_out':
        case 'startup_failure':
            return 'failure';
        case 'cancelled':
            return 'stopped';
        default:
            return 'ended';
    }
}

/** The same colours as the pull request badges, so both lists read alike. */
export const agentRunTone: Record<AgentRunState, string> = {
    running: 'border-sky-500/40 text-sky-700 dark:text-sky-400',
    success: 'border-emerald-500/40 text-emerald-700 dark:text-emerald-400',
    failure: 'border-red-500/40 text-red-700 dark:text-red-400',
    stopped: 'border-border text-muted-foreground',
    ended: 'border-border text-muted-foreground',
};

/** "admin": the repository without its owner, or '' when unknown. */
export function agentRunRepository(run: AgentRunSummary): string {
    return run.repository === null
        ? ''
        : run.repository.slice(run.repository.lastIndexOf('/') + 1);
}
