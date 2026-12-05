import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { describe, expect, it } from 'vitest';
import { TrackerClient } from '../src/client.js';
import { createMcpServer } from '../src/mcp.js';
import type { RecordedRequest, Responder } from './helpers.js';
import {
    BASE_URL,
    createdPayload,
    fakeFetch,
    issueDetail,
    TOKEN,
} from './helpers.js';

const EXPECTED_TOOLS = [
    'add_comment',
    'archive_issue',
    'create_issue',
    'get_issue',
    'list_labels',
    'list_members',
    'list_projects',
    'list_templates',
    'search_issues',
    'set_issue_status',
    'unarchive_issue',
    'update_issue',
];

// Every request any MCP tool may make. Anything else (project archive,
// member or label management, bulk edits) must be unreachable.
const ALLOWED_REQUESTS = [
    /^GET \/api\/projects$/,
    /^GET \/api\/templates$/,
    /^GET \/api\/labels$/,
    /^GET \/api\/members$/,
    /^GET \/api\/issues$/,
    /^GET \/api\/issues\/[A-Z][A-Z0-9]*-\d+$/,
    /^POST \/api\/issues$/,
    /^PATCH \/api\/issues\/[A-Z][A-Z0-9]*-\d+$/,
    /^PATCH \/api\/issues\/[A-Z][A-Z0-9]*-\d+\/status$/,
    /^POST \/api\/issues\/[A-Z][A-Z0-9]*-\d+\/comments$/,
    /^DELETE \/api\/issues\/[A-Z][A-Z0-9]*-\d+$/,
    /^POST \/api\/issues\/[A-Z][A-Z0-9]*-\d+\/restore$/,
];

const okResponder: Responder = (request) => {
    const path = request.url.pathname;

    if (request.method === 'GET' && path === '/api/issues') {
        return {
            body: {
                data: [],
                meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 },
            },
        };
    }

    if (
        request.method === 'GET' &&
        /^\/api\/(projects|templates|labels|members)$/.test(path)
    ) {
        return { body: [] };
    }

    if (path.endsWith('/comments')) {
        return {
            status: 201,
            body: { id: 9, body: 'x', user: 'Dev', createdAt: 'now' },
        };
    }

    if (request.method === 'POST' && path === '/api/issues') {
        return { status: 201, body: createdPayload };
    }

    return { body: issueDetail };
};

async function connect(responder: Responder = okResponder) {
    const { fetch, calls } = fakeFetch(responder);
    const server = createMcpServer(
        new TrackerClient({ baseUrl: BASE_URL, token: TOKEN, fetch }),
    );
    const [clientTransport, serverTransport] =
        InMemoryTransport.createLinkedPair();
    const client = new Client({ name: 'test', version: '1.0.0' });

    await server.connect(serverTransport);
    await client.connect(clientTransport);

    return { client, calls };
}

function text(result: Awaited<ReturnType<Client['callTool']>>): string {
    const content = result.content as Array<{ type: string; text: string }>;

    return content.map((part) => part.text).join('');
}

const signature = (request: RecordedRequest) =>
    `${request.method} ${request.url.pathname}`;

const VALID_ARGUMENTS: Record<string, Record<string, unknown>> = {
    add_comment: { identifier: 'TRACK-5', body: 'hi' },
    archive_issue: { identifier: 'TRACK-5', reason: 'dup' },
    create_issue: { project: 'TRACK', title: 't', template: 'Chore' },
    get_issue: { identifier: 'TRACK-5' },
    list_labels: { project: 'TRACK' },
    list_members: { project: 'TRACK' },
    list_projects: {},
    list_templates: {},
    search_issues: { project: 'TRACK', search: 'x' },
    set_issue_status: { identifier: 'TRACK-5', status: 'done' },
    unarchive_issue: { identifier: 'TRACK-5' },
    update_issue: {
        identifier: 'TRACK-5',
        title: 'x',
        append_description: 'more',
    },
};

describe('MCP tool list', () => {
    it('exposes exactly the agreed tools', async () => {
        const { client } = await connect();
        const { tools } = await client.listTools();

        expect(tools.map((tool) => tool.name).sort()).toEqual(EXPECTED_TOOLS);
    });

    it('contains none of the forbidden admin or bulk actions', async () => {
        const { client } = await connect();
        const { tools } = await client.listTools();
        const forbidden =
            /project.*(archive|delete|restore|update|create)|(archive|delete|restore|update|create).*project|member.*(add|remove|update|invite)|(add|remove|update|invite).*member|label.*(create|update|delete)|(create|update|delete).*label|template.*(create|update|delete)|(create|update|delete).*template|categor|bulk|attach/i;

        for (const tool of tools) {
            expect(tool.name).not.toMatch(forbidden);
        }
    });

    it('marks read tools read-only and archive as destructive', async () => {
        const { client } = await connect();
        const { tools } = await client.listTools();
        const byName = Object.fromEntries(
            tools.map((tool) => [tool.name, tool]),
        );

        expect(byName.get_issue!.annotations?.readOnlyHint).toBe(true);
        expect(byName.search_issues!.annotations?.readOnlyHint).toBe(true);
        expect(byName.archive_issue!.annotations?.destructiveHint).toBe(true);
    });

    it('only ever reaches the allowed endpoints', async () => {
        const { client, calls } = await connect();

        for (const name of EXPECTED_TOOLS) {
            const result = await client.callTool({
                name,
                arguments: VALID_ARGUMENTS[name],
            });

            expect(result.isError, `${name}: ${text(result)}`).toBeFalsy();
        }

        expect(calls.length).toBeGreaterThanOrEqual(EXPECTED_TOOLS.length);

        for (const call of calls) {
            expect(
                ALLOWED_REQUESTS.some((pattern) =>
                    pattern.test(signature(call)),
                ),
                signature(call),
            ).toBe(true);
        }
    });
});

describe('MCP tool calls', () => {
    it('creates an issue and returns the API payload as JSON', async () => {
        const { client, calls } = await connect();

        const result = await client.callTool({
            name: 'create_issue',
            arguments: {
                project: 'track',
                title: '  Add export ',
                template: 'Feature request',
                labels: ['backend', 'Backend'],
                priority: 'high',
            },
        });

        expect(result.isError).toBeFalsy();
        expect(JSON.parse(text(result))).toEqual(createdPayload);
        expect(calls[0]!.json).toEqual({
            project: 'TRACK',
            title: 'Add export',
            template: 'Feature request',
            type: 'feature',
            priority: 'high',
            labels: ['backend'],
        });
    });

    it('surfaces a 404 for an issue the token cannot see', async () => {
        const { client } = await connect(() => ({
            status: 404,
            body: {
                message: 'No query results for model [App\\Models\\Issue].',
            },
        }));

        const result = await client.callTool({
            name: 'get_issue',
            arguments: { identifier: 'OTHER-1' },
        });

        expect(result.isError).toBe(true);
        expect(text(result)).toBe(
            'Could not show OTHER-1: it does not exist, or this token cannot see it.',
        );
    });

    it('surfaces a 403 as a sentence naming the refused action', async () => {
        const { client } = await connect(() => ({
            status: 403,
            body: { message: 'This action is unauthorized.' },
        }));

        const result = await client.callTool({
            name: 'archive_issue',
            arguments: { identifier: 'OTHER-1' },
        });

        expect(result.isError).toBe(true);
        expect(text(result)).toBe(
            'Not allowed to archive OTHER-1: This action is unauthorized.',
        );
    });

    it('rejects a malformed identifier without calling the API', async () => {
        const { client, calls } = await connect();

        const result = await client.callTool({
            name: 'update_issue',
            arguments: { identifier: 'bulk', title: 'x' },
        });

        expect(result.isError).toBe(true);
        expect(text(result)).toContain('not an issue identifier');
        expect(calls).toHaveLength(0);
    });

    it('rejects an empty title without calling the API', async () => {
        const { client, calls } = await connect();

        const result = await client.callTool({
            name: 'create_issue',
            arguments: { project: 'TRACK', title: '   ', template: 'Chore' },
        });

        expect(result.isError).toBe(true);
        expect(calls).toHaveLength(0);
    });

    it('rejects a wrongly typed argument', async () => {
        const { client, calls } = await connect();

        const result = await client.callTool({
            name: 'search_issues',
            arguments: { per_page: 'lots' },
        });

        expect(result.isError).toBe(true);
        expect(calls).toHaveLength(0);
    });

    it('rejects an unknown status value', async () => {
        const { client, calls } = await connect();

        const result = await client.callTool({
            name: 'set_issue_status',
            arguments: { identifier: 'TRACK-5', status: 'closed' },
        });

        expect(result.isError).toBe(true);
        expect(calls).toHaveLength(0);
    });

    it('unassigns and detaches with null', async () => {
        const { client, calls } = await connect();

        await client.callTool({
            name: 'update_issue',
            arguments: { identifier: 'TRACK-5', assignee: null, parent: null },
        });

        expect(calls[0]!.json).toEqual({ assignee: null, parent: null });
    });

    it('passes search filters through', async () => {
        const { client, calls } = await connect();

        await client.callTool({
            name: 'search_issues',
            arguments: {
                project: 'track',
                assignee: 'none',
                archived: 'only',
                page: 2,
                per_page: 5,
            },
        });

        expect(Object.fromEntries(calls[0]!.url.searchParams)).toEqual({
            project: 'TRACK',
            assignee: 'none',
            archived: 'only',
            page: '2',
            per_page: '5',
        });
    });
});
