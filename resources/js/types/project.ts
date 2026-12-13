export interface SidebarProjectCounts {
    backlog: number;
    in_progress: number;
    in_review: number;
    done: number;
}

export interface SidebarProject {
    id: number;
    key: string;
    name: string;
    color: string;
    active: boolean;
    counts: SidebarProjectCounts;
}

export interface SidebarCategory {
    id: number;
    name: string;
    parentId: number | null;
    depth: number;
    projects: SidebarProject[];
}

export interface SidebarCategories {
    recent: SidebarProject[];
    tree: SidebarCategory[];
    uncategorized: SidebarProject[];
}

export interface ProjectRepoLink {
    name: string;
    url: string;
}

export interface ProjectLinks {
    docs: string | null;
    production: string | null;
    repos: ProjectRepoLink[];
}

export type ProjectLevel = 'read' | 'write' | 'admin';

export type OrganizationRole = 'owner' | 'admin' | 'member' | 'guest';

export interface ProjectMember {
    id: number;
    name: string;
    email: string;
    level: ProjectLevel;
    ownIssuesOnly: boolean;
}

export interface AssignableMember {
    id: number;
    name: string;
    email: string;
}

export interface OrganizationMember {
    id: number;
    name: string;
    email: string;
    role: OrganizationRole;
}

export interface OrganizationInvitation {
    id: number;
    email: string;
    role: OrganizationRole;
    projectName: string | null;
    level: ProjectLevel | null;
    expiresAt: string;
}

export interface Project {
    id: number;
    key: string;
    name: string;
    description: string | null;
    color: string;
    categoryId: number | null;
    projectTypeId: number | null;
    level: ProjectLevel;
    githubRepos: string[];
    /** The linked repo Claude works in, or null. */
    agentRepo?: string | null;
    hasGithubToken?: boolean;
    claudeEnabled?: boolean;
    /** Shared facts every Claude check in this project reads. */
    claudeContext?: string | null;
    productionUrl: string | null;
    archiveAfterDays: number | null;
    links: ProjectLinks;
    openCount: number;
    issuesCount: number;
    keyLocked: boolean;
    canSyncAzure: boolean;
}

export interface ProjectTypeOption {
    id: number;
    name: string;
}

export interface ProjectCategory {
    id: number;
    name: string;
    parentId: number | null;
    depth: number;
    projectsCount?: number;
}

export interface OrganizationSummary {
    id: number;
    name: string;
    slug: string;
    canManage: boolean;
    canViewLibrary: boolean;
    aiDrafting: boolean;
    /** Projects where Claude is on: empty when the organization has it off. */
    claudeProjectIds: number[];
}
