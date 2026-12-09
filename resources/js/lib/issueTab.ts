export const issueTabs = ['details', 'ai'] as const;

export type IssueTab = (typeof issueTabs)[number];

const param = 'tab';

// Only used to resolve relative URLs such as Inertia's `page.url`; the origin
// never leaves this module.
const base = 'http://localhost';

function isIssueTab(value: string | null): value is IssueTab {
    return issueTabs.some((tab) => tab === value);
}

/**
 * The tab a URL asks for. Anything missing or unknown is the details tab, and
 * so is the AI tab when the issue has no AI features to show.
 */
export function issueTabFrom(url: string, aiAvailable: boolean): IssueTab {
    const tab = new URL(url, base).searchParams.get(param);

    if (!aiAvailable || !isIssueTab(tab)) {
        return 'details';
    }

    return tab;
}

/**
 * The same-origin path for the URL with the tab written into its query. The
 * default tab leaves no parameter behind, so a plain issue link stays plain.
 * Other parameters and the hash are kept.
 */
export function urlWithIssueTab(url: string, tab: IssueTab): string {
    const parsed = new URL(url, base);

    if (tab === 'details') {
        parsed.searchParams.delete(param);
    } else {
        parsed.searchParams.set(param, tab);
    }

    return `${parsed.pathname}${parsed.search}${parsed.hash}`;
}
