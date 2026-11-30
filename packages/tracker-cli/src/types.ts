import type { ArchivedMode, IssueType, Priority, Status } from './inputs.js';

export interface Project {
    key: string;
    name: string;
    archived_at: string | null;
}

export interface Template {
    name: string;
    type: string | null;
    priority: string | null;
    labels: string[];
}

export interface Label {
    name: string;
    color: string | null;
}

export interface Member {
    name: string | null;
    email: string;
}

export interface WorkflowState {
    id: number;
    name: string;
    category: string;
}

export interface IssueSummary {
    identifier: string;
    title: string;
    type: string;
    status: string;
    workflow_state: WorkflowState | null;
    priority: string;
    project: string;
    parent: string | null;
    assignee: string | null;
    labels: string[];
    url: string;
    archived_at: string | null;
}

export interface IssueDetail extends IssueSummary {
    description: string | null;
    branch_name: string;
    owner: string | null;
    archive_reason: string | null;
    closed_at: string | null;
}

/** What create and status changes answer with. */
export interface IssuePayload {
    identifier: string;
    url: string;
    title: string;
    branch_name: string;
    parent: string | null;
    owner: string | null;
    assignee: string | null;
}

export interface IssuePage {
    data: IssueSummary[];
    meta: {
        total: number;
        per_page: number;
        current_page: number;
        last_page: number;
    };
}

export interface Comment {
    id: number;
    body: string;
    user: string | null;
    createdAt: string;
}

export interface Attachment {
    id: number;
    name: string;
}

export interface ArchiveResult {
    identifier: string;
    url: string;
    archived_at: string | null;
    archive_reason?: string | null;
}

export interface IssueFilters {
    project?: string;
    search?: string;
    status?: Status;
    type?: IssueType;
    priority?: Priority;
    label?: string;
    assignee?: string;
    parent?: string;
    source?: string;
    archived?: ArchivedMode;
    page?: number;
    perPage?: number;
}

export interface NewIssue {
    project: string;
    title: string;
    template: string;
    type?: IssueType;
    description?: string;
    priority?: Priority;
    labels?: string[];
    assignee?: string;
    parent?: string;
    source?: string;
    externalRef?: string;
}

/** Omitted fields are left alone; null (or a blank string) clears assignee and parent. */
export interface IssueChanges {
    title?: string;
    type?: IssueType;
    priority?: Priority;
    labels?: string[];
    assignee?: string | null;
    parent?: string | null;
    description?: string | null;
    appendDescription?: string;
}
