import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import type { CallToolResult } from '@modelcontextprotocol/sdk/types.js';
import { z } from 'zod';
import type { TrackerClient } from './client.js';
import { TrackerError } from './errors.js';
import { ARCHIVED_MODES, PRIORITIES, STATUSES, TYPES } from './inputs.js';

const issueId = z.string().describe('Issue identifier, e.g. TRACK-123');
const projectKey = z.string().describe('Project key, e.g. TRACK');

const READ = { readOnlyHint: true, openWorldHint: false } as const;
const WRITE = {
    readOnlyHint: false,
    destructiveHint: false,
    openWorldHint: false,
} as const;

/**
 * Deliberately narrow: issue work only. Project archive and restore, member,
 * label, template and category management, bulk edits and attachments are not
 * reachable from here, whatever the token itself may be allowed to do.
 */
export function createMcpServer(client: TrackerClient): McpServer {
    const server = new McpServer(
        { name: 'tracker', version: '0.1.0' },
        {
            instructions:
                'Read and update issues in the Tracker. Use list_projects, list_templates, list_labels and list_members to discover valid values before creating an issue.',
        },
    );

    server.registerTool(
        'list_projects',
        {
            title: 'List projects',
            description: 'Projects this token can see, with their keys.',
            annotations: READ,
        },
        () => run(() => client.listProjects()),
    );

    server.registerTool(
        'list_templates',
        {
            title: 'List templates',
            description:
                'Issue templates (name, type, priority, labels) for a project, or the first organisation.',
            inputSchema: { project: projectKey.optional() },
            annotations: READ,
        },
        ({ project }) => run(() => client.listTemplates(project)),
    );

    server.registerTool(
        'list_labels',
        {
            title: 'List labels',
            description:
                'Labels available to a project, or the first organisation.',
            inputSchema: { project: projectKey.optional() },
            annotations: READ,
        },
        ({ project }) => run(() => client.listLabels(project)),
    );

    server.registerTool(
        'list_members',
        {
            title: 'List members',
            description: 'Members of a project: the valid assignee emails.',
            inputSchema: { project: projectKey },
            annotations: READ,
        },
        ({ project }) => run(() => client.listMembers(project)),
    );

    server.registerTool(
        'search_issues',
        {
            title: 'Search issues',
            description:
                'List issues, newest numbering last, filtered by any combination of the arguments. Paged: read meta.total and meta.last_page.',
            inputSchema: {
                project: projectKey.optional(),
                search: z
                    .string()
                    .optional()
                    .describe('Matches title, identifier or description'),
                status: z.enum(STATUSES).optional(),
                type: z.enum(TYPES).optional(),
                priority: z.enum(PRIORITIES).optional(),
                label: z.string().optional(),
                assignee: z
                    .string()
                    .optional()
                    .describe('An email, or "none" for unassigned'),
                parent: issueId
                    .optional()
                    .describe('Only children of this epic'),
                source: z
                    .string()
                    .optional()
                    .describe('Only issues filed by this app'),
                archived: z
                    .enum(ARCHIVED_MODES)
                    .optional()
                    .describe('Default exclude'),
                page: z.number().int().min(1).optional(),
                per_page: z
                    .number()
                    .int()
                    .min(1)
                    .max(200)
                    .optional()
                    .describe('Default 50'),
            },
            annotations: READ,
        },
        ({ per_page, ...filters }) =>
            run(() => client.listIssues({ ...filters, perPage: per_page })),
    );

    server.registerTool(
        'get_issue',
        {
            title: 'Show issue',
            description:
                'The whole of one issue: description, status, labels, assignee, parent, links.',
            inputSchema: { identifier: issueId },
            annotations: READ,
        },
        ({ identifier }) => run(() => client.getIssue(identifier)),
    );

    server.registerTool(
        'create_issue',
        {
            title: 'Create issue',
            description:
                'File a new issue. Project, title and template are required; the template fills the description, priority and labels you leave out.',
            inputSchema: {
                project: projectKey,
                title: z.string(),
                template: z
                    .string()
                    .describe('Template name, see list_templates'),
                type: z
                    .enum(TYPES)
                    .optional()
                    .describe('Default feature; sets the branch prefix'),
                description: z.string().optional(),
                priority: z.enum(PRIORITIES).optional(),
                labels: z
                    .array(z.string())
                    .optional()
                    .describe('Label names, see list_labels'),
                assignee: z
                    .string()
                    .optional()
                    .describe('Email of a project member, see list_members'),
                parent: issueId.optional().describe('Epic to file this under'),
                source: z
                    .string()
                    .optional()
                    .describe('The filing app; needs external_ref'),
                external_ref: z
                    .string()
                    .optional()
                    .describe("That app's id; makes the call idempotent"),
            },
            annotations: WRITE,
        },
        ({ external_ref, ...input }) =>
            run(() =>
                client.createIssue({ ...input, externalRef: external_ref }),
            ),
    );

    server.registerTool(
        'update_issue',
        {
            title: 'Edit issue',
            description:
                'Change any of an issue\'s fields. Omitted fields stay as they are. labels replaces the whole set. null (or "") unassigns or detaches from the epic. Use set_issue_status for status.',
            inputSchema: {
                identifier: issueId,
                title: z.string().optional(),
                type: z.enum(TYPES).optional(),
                priority: z.enum(PRIORITIES).optional(),
                labels: z.array(z.string()).optional(),
                assignee: z.string().nullable().optional(),
                parent: z.string().nullable().optional(),
                description: z
                    .string()
                    .nullable()
                    .optional()
                    .describe('Replaces the description'),
                append_description: z
                    .string()
                    .optional()
                    .describe(
                        'Added after a blank line; cannot be combined with description',
                    ),
            },
            annotations: WRITE,
        },
        ({ identifier, append_description, ...changes }) =>
            run(() =>
                client.updateIssue(identifier, {
                    ...changes,
                    appendDescription: append_description,
                }),
            ),
    );

    server.registerTool(
        'set_issue_status',
        {
            title: 'Change status',
            description: 'Move an issue. done stamps it closed.',
            inputSchema: { identifier: issueId, status: z.enum(STATUSES) },
            annotations: { ...WRITE, idempotentHint: true },
        },
        ({ identifier, status }) =>
            run(() => client.setStatus(identifier, status)),
    );

    server.registerTool(
        'add_comment',
        {
            title: 'Add comment',
            description: 'Post a comment on an issue. Markdown is rendered.',
            inputSchema: { identifier: issueId, body: z.string() },
            annotations: WRITE,
        },
        ({ identifier, body }) =>
            run(() => client.addComment(identifier, body)),
    );

    server.registerTool(
        'archive_issue',
        {
            title: 'Archive issue',
            description:
                'Soft-archive an issue (hidden from lists, kept on record, reversible with unarchive_issue).',
            inputSchema: { identifier: issueId, reason: z.string().optional() },
            annotations: {
                readOnlyHint: false,
                destructiveHint: true,
                idempotentHint: true,
                openWorldHint: false,
            },
        },
        ({ identifier, reason }) =>
            run(() => client.archiveIssue(identifier, reason)),
    );

    server.registerTool(
        'unarchive_issue',
        {
            title: 'Unarchive issue',
            description: 'Restore an archived issue.',
            inputSchema: { identifier: issueId },
            annotations: { ...WRITE, idempotentHint: true },
        },
        ({ identifier }) => run(() => client.unarchiveIssue(identifier)),
    );

    return server;
}

export async function serveStdio(client: TrackerClient): Promise<void> {
    const server = createMcpServer(client);
    // The stdio transport does not report the client hanging up, so stdin
    // ending is what settles this. The server is not closed here: a request
    // still in flight keeps the process alive until its answer is written.
    const ended = new Promise<void>((resolve) => {
        process.stdin.once('end', resolve);
        process.stdin.once('close', resolve);
    });

    await server.connect(new StdioServerTransport());
    await ended;
}

async function run(call: () => Promise<unknown>): Promise<CallToolResult> {
    try {
        const result = await call();

        return {
            content: [{ type: 'text', text: JSON.stringify(result, null, 2) }],
        };
    } catch (error) {
        if (error instanceof TrackerError) {
            return {
                isError: true,
                content: [{ type: 'text', text: error.message }],
            };
        }

        throw error;
    }
}
