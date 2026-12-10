export type PullRequestState = 'open' | 'draft' | 'merged' | 'closed';

export interface PullRequestSummary {
    repository: string;
    number: number;
    url: string;
    title: string | null;
    /** Null when the tracker cannot tell (an old pull request never seen merged). */
    state: PullRequestState | null;
}

/** GitHub's own colours for each state, so the badge reads at a glance. */
export const pullRequestTone: Record<PullRequestState, string> = {
    open: 'border-emerald-500/40 text-emerald-700 dark:text-emerald-400',
    draft: 'border-border text-muted-foreground',
    merged: 'border-violet-500/40 text-violet-700 dark:text-violet-400',
    closed: 'border-red-500/40 text-red-700 dark:text-red-400',
};

/**
 * What the ticket shows: its recorded pull requests, or the single link from
 * before they were recorded, without a state.
 */
export function pullRequestsToShow(
    recorded: PullRequestSummary[] | null | undefined,
    legacyUrl: string | null,
): PullRequestSummary[] {
    if (recorded && recorded.length > 0) {
        return recorded;
    }

    const match = legacyUrl?.match(
        /^https:\/\/github\.com\/([^/]+\/[^/]+)\/pull\/(\d+)/,
    );

    if (!legacyUrl) {
        return [];
    }

    return [
        {
            repository: match ? match[1].toLowerCase() : '',
            number: match ? Number(match[2]) : 0,
            url: legacyUrl,
            title: null,
            state: null,
        },
    ];
}

/** "app #58": the repository without its owner, and the number. */
export function pullRequestLabel(pullRequest: PullRequestSummary): string {
    if (pullRequest.number === 0) {
        return '';
    }

    const name = pullRequest.repository.slice(
        pullRequest.repository.lastIndexOf('/') + 1,
    );

    return `${name} #${pullRequest.number}`;
}
