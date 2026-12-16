import type { PlanStep } from '@/lib/agentPlan';
import type { ActiveAgentRun } from '@/lib/agentProgress';
import type { AgentRunSummary } from '@/lib/agentRuns';
import type { PullRequestSummary } from '@/lib/pullRequests';

export interface IssueUser {
    id: number;
    name: string;
    email: string;
}

export interface IssueComment {
    /** Set once the author has edited it. */
    editedAt?: string | null;
    id: number;
    body: string;
    createdAt: string;
    user: IssueUser | null;
}

export type ReadinessRating = 'met' | 'partial' | 'missing' | 'n/a';

/** One thing that keeps a checklist point from met. */
export interface ReadinessGap {
    criterion: string;
    problem: string;
    /** The question that settles it; '' when it needs no answer. */
    question: string;
    /** The likely answer to the question, or without one the text to add; '' when there is no basis. */
    suggestion: string;
    kind: 'technical' | 'domain' | '';
    repository: string;
    /** The ticket that must be built first; '' when it waits on none. */
    waits_on: string;
}

export interface IssueReadiness {
    ready: boolean;
    /** Enough to begin: goal and result clear, nothing wholly missing. */
    canStart: boolean;
    /** 0 to 100; null for checks from before the score. */
    score: number | null;
    /** The checklist ratings; null for checks from before the checklist. */
    criteria: Record<string, ReadinessRating> | null;
    summary: string;
    /** What keeps it from ready, each once; null for checks from before gaps. */
    gaps: ReadinessGap[] | null;
    missing: string[];
    questions: string[];
    /** Claude's likely answer per question, at the same position; '' when it had no basis. */
    suggestions: string[];
    /** Per question: 'technical' (the developer decides), 'domain' (ask the product owner), or '' for older checks. */
    questionKinds: string[];
    /** Per question: the repository it is about, or '' for the ticket as a whole. */
    questionRepositories: string[];
    /** Per checklist point that is not met: text Claude suggests adding to the ticket. */
    advice: Record<string, string>;
    /** The repositories Claude builds it in, in order; empty when the check named none. */
    repositories: string[];
    /** Where each of those repositories is, for a plan of two or more; empty otherwise. */
    repositorySteps: PlanStep[];
    /** Tickets the check says this one waits on, open and not linked yet: offered as blocked-by links. */
    blockerSuggestions: { identifier: string; title: string }[];
    checkedAt: string;
    checkedBy: string | null;
    /** The questions were already posted as a comment. */
    posted: boolean;
    /** The ticket changed after this check. */
    stale: boolean;
}

export interface DescriptionRevision {
    id: number;
    /** The description as it was before the change. */
    description: string;
    reason:
        | 'before_improve'
        | 'before_restore'
        | 'before_answers'
        | 'before_chat'
        | null;
    createdAt: string;
    user: string | null;
}

export interface IssueAttachment {
    id: number;
    name: string;
    size: number;
    /** Raster images are served inline, so they get a thumbnail. */
    isImage: boolean;
    url: string;
    user: IssueUser | null;
    createdAt: string;
    canDelete: boolean;
}

export type TimelineItem =
    | {
          kind: 'comment';
          id: number;
          createdAt: string;
          /** Set once the author has edited it; null means untouched since posting. */
          editedAt: string | null;
          user: IssueUser | null;
          /** Who wrote it when no member did, such as Claude after a run. */
          authorName: string | null;
          body: string;
      }
    | {
          kind: 'activity';
          id: number;
          createdAt: string;
          user: IssueUser | null;
          type: string;
          data: Record<string, string | number | null> | null;
      }
    | {
          kind: 'commit';
          id: number;
          createdAt: string;
          sha: string;
          shortSha: string;
          message: string;
          url: string | null;
          authorName: string | null;
      };

export interface Issue {
    id: number;
    identifier: string;
    title: string;
    description: string | null;
    /** How to build it, for the developer; the description says what and why. */
    technical: string | null;
    type: 'feature' | 'fix';
    template: { name: string } | null;
    priority: 'none' | 'low' | 'medium' | 'high' | 'urgent';
    status: 'backlog' | 'in_progress' | 'in_review' | 'done';
    workflowStateId: number | null;
    branchName: string;
    branchUrl: string | null;
    commitsUrl: string | null;
    githubPrUrl: string | null;
    /** Every pull request for the ticket with its state; only on the issue page. */
    pullRequests?: PullRequestSummary[] | null;
    /** The dev agent runs, oldest first; only on the issue page. */
    agentRuns?: AgentRunSummary[] | null;
    /** The run building the ticket now, which locks its title and description. */
    activeAgentRun?: ActiveAgentRun | null;
    project: {
        key: string;
        name: string;
    };
    owner: IssueUser | null;
    /** Who reported it when that is not the member who filed it, e.g. a client. */
    reporterName: string | null;
    /** Set when another app filed this on behalf of someone with no account here. */
    externalReporter: string | null;
    /** Relations to other issues, both directions already resolved. */
    links: {
        id: number;
        relation: string;
        label: string;
        issue: { identifier: string; title: string; status: Issue['status'] };
    }[];
    /** How many people follow this issue, and whether you are one of them. */
    watcherCount: number;
    watching: boolean;
    /** The app that filed it and, where configured, a link back to its record. */
    originatingReport: {
        source: string;
        label: string;
        reference: string | null;
        url: string | null;
    } | null;
    assignee: IssueUser | null;
    /** An assignee with no account here; never set together with `assignee`. */
    assigneeName: string | null;
    createdAt: string;
    archivedAt: string | null;
    archiveReason: string | null;
    azureBoard: string | null;
    /** The last readiness verdict, or null when never checked. */
    ready?: boolean | null;
    readinessScore?: number | null;
    readinessCanStart?: boolean | null;
    /** On the board only: the tickets this one waits on that are not done. */
    blockedBy?: string[] | null;
    /**
     * On the board only, for backlog tickets: 0 Claude can start it, 1 not
     * ready yet, 2 waiting on another ticket. The lane comes sorted by it.
     */
    backlogGroup?: 0 | 1 | 2 | null;
    /** In Progress only, on the board: 10 started, 40 committed, 70 pull request. */
    devProgress?: number | null;
    childrenCount: number;
    childrenDoneCount: number;
    parent: IssueParent | null;
    children: {
        identifier: string;
        title: string;
        status: Issue['status'];
    }[];
    labels: IssueLabel[];
    comments: IssueComment[];
}

export interface IssueParent {
    id: number;
    identifier: string;
    title: string;
}

/** The card has an epic, but it is filtered off the board. */
export interface OffBoardParent {
    offBoard: true;
}

export type BoardIssue = Omit<Issue, 'parent'> & {
    parent: IssueParent | OffBoardParent | null;
};

export interface EpicOption {
    id: number;
    identifier: string;
    title: string;
}

export type LabelColor =
    'gray' | 'red' | 'yellow' | 'green' | 'blue' | 'purple';

export interface IssueLabel {
    id: number;
    name: string;
    color: LabelColor;
}

export interface IssueFilters {
    search: string | null;
    project_id: number | null;
    status: Issue['status'] | null;
    type: Issue['type'] | null;
    priority: Issue['priority'] | null;
    label_id: number | null;
    azure_board: string | null;
}

export interface SavedView {
    id: number;
    name: string;
    project_id: number | null;
    criteria: Partial<IssueFilters>;
}

export interface AppNotification {
    id: string;
    read: boolean;
    createdAt: string | null;
    data: {
        type:
            | 'issue_assigned'
            | 'comment_mention'
            | 'issue_commented'
            | 'issue_status_changed'
            | 'azure_conflict';
        issueIdentifier: string;
        issueTitle: string;
        actorName: string;
        excerpt: string | null;
    };
}

export type Cadence = 'none' | 'daily' | 'weekly' | 'monthly';

export interface IssueTemplate {
    id: number;
    name: string;
    description: string | null;
    type: Issue['type'] | null;
    priority: Issue['priority'] | null;
    labelIds: number[];
    cadence: Cadence;
    nextRunAt: string | null;
    targetProjectId: number | null;
}

/** A message in a ticket's chat with Claude on the AI tab. */
export interface ChatMessage {
    id: string;
    messageId: number;
    kind: 'message';
    role: 'person' | 'claude';
    author: string | null;
    body: string;
    /** The ticket parts a reply of Claude's changed. */
    changed: ('description' | 'technical')[];
    undone: boolean;
    /** The pull request the message is about, with what the owner needs to approve it. */
    pullRequest: ChatPullRequest | null;
    createdAt: string;
}

export interface ChatPullRequest {
    id: number;
    number: number;
    url: string;
    repository: string;
    state: 'open' | 'draft' | 'closed' | 'merged' | null;
    checks: 'pending' | 'success' | 'failure' | null;
    /** Why it needs the owner's eye; empty when it is small and plain. */
    risk: string[];
    approvedBy: string | null;
}

/** What the build did, shown between the chat's messages. */
export interface ChatEvent {
    id: string;
    kind: 'event';
    type:
        | 'agent_started'
        | 'agent_finished'
        | 'pr_opened'
        | 'pr_merged'
        | 'linked';
    data: Record<string, unknown> | null;
    author: string | null;
    createdAt: string;
}

export type ChatItem = ChatMessage | ChatEvent;
