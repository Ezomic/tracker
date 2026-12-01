import { describe, expect, it } from 'vitest';
import { TrackerClient } from '../src/client.js';
import { ApiError, UsageError } from '../src/errors.js';
import type { Responder } from './helpers.js';
import {
    BASE_URL,
    createdPayload,
    fakeFetch,
    issueDetail,
    TOKEN,
} from './helpers.js';

function client(responder?: Responder, baseUrl = BASE_URL) {
    const { fetch, calls } = fakeFetch(responder);

    return {
        client: new TrackerClient({ baseUrl, token: TOKEN, fetch }),
        calls,
    };
}

describe('TrackerClient requests', () => {
    it('sends the bearer token as JSON to the configured API', async () => {
        const { client: tracker, calls } = client(() => ({ body: [] }));

        await tracker.listProjects();

        expect(calls).toHaveLength(1);
        expect(calls[0]!.url.href).toBe('https://tracker.example/api/projects');
        expect(calls[0]!.headers.get('Authorization')).toBe(`Bearer ${TOKEN}`);
        expect(calls[0]!.headers.get('Accept')).toBe('application/json');
    });

    it('keeps a sub-path in the base URL', async () => {
        const { client: tracker, calls } = client(
            () => ({ body: [] }),
            'https://example.com/tracker',
        );

        await tracker.listProjects();

        expect(calls[0]!.url.href).toBe(
            'https://example.com/tracker/api/projects',
        );
    });

    it('never follows a redirect, so the token cannot leave the configured host', async () => {
        const { client: tracker, calls } = client(() => ({
            status: 302,
            headers: { Location: 'https://evil.example/api/projects' },
        }));

        await expect(tracker.listProjects()).rejects.toThrow(
            /redirect to https:\/\/evil\.example/,
        );
        expect(calls).toHaveLength(1);
        expect(calls[0]!.redirect).toBe('manual');
    });

    it('normalises a lowercase, padded identifier before it reaches the URL', async () => {
        const { client: tracker, calls } = client(() => ({
            body: issueDetail,
        }));

        await tracker.getIssue('  track-5 ');

        expect(calls[0]!.url.pathname).toBe('/api/issues/TRACK-5');
    });

    it.each([
        '',
        '   ',
        'bulk',
        '../projects/TRACK',
        'TRACK-1/../bulk',
        'TRACK-',
        '-5',
        'TRACK-5?x=1',
        'TRACK–5',
    ])(
        'rejects %j as an identifier without sending anything',
        async (identifier) => {
            const { client: tracker, calls } = client();

            await expect(tracker.getIssue(identifier)).rejects.toBeInstanceOf(
                UsageError,
            );
            expect(calls).toHaveLength(0);
        },
    );

    it('rejects a malformed project key without sending anything', async () => {
        const { client: tracker, calls } = client();

        await expect(tracker.listMembers('TR/../X')).rejects.toBeInstanceOf(
            UsageError,
        );
        expect(calls).toHaveLength(0);
    });
});

describe('TrackerClient errors', () => {
    it('explains a 401 as a token problem', async () => {
        const { client: tracker } = client(() => ({
            status: 401,
            body: { message: 'Unauthenticated.' },
        }));

        await expect(tracker.listProjects()).rejects.toThrow(
            /token was rejected/,
        );
    });

    it('names the action a 403 refused, with the API reason', async () => {
        const { client: tracker } = client(() => ({
            status: 403,
            body: {
                message: 'Service accounts may only read and file issues.',
            },
        }));

        await expect(tracker.archiveIssue('TRACK-5')).rejects.toThrow(
            'Not allowed to archive TRACK-5: Service accounts may only read and file issues.',
        );
    });

    it('turns a missing ability into a plain sentence', async () => {
        const { client: tracker } = client(() => ({
            status: 403,
            body: { message: 'This token is not allowed to issues:create.' },
        }));

        await expect(
            tracker.createIssue({
                project: 'TRACK',
                title: 'x',
                template: 'Chore',
            }),
        ).rejects.toThrow(
            /Not allowed to create an issue in TRACK: This token is not allowed to issues:create\./,
        );
    });

    it('says a 404 may mean the token cannot see the issue', async () => {
        const { client: tracker } = client(() => ({
            status: 404,
            body: {
                message: 'No query results for model [App\\Models\\Issue].',
            },
        }));

        const error = await tracker
            .getIssue('OTHER-1')
            .catch((e: unknown) => e);

        expect(error).toBeInstanceOf(ApiError);
        expect((error as ApiError).status).toBe(404);
        expect((error as ApiError).message).toBe(
            'Could not show OTHER-1: it does not exist, or this token cannot see it.',
        );
    });

    it('lists every validation message on a 422', async () => {
        const { client: tracker } = client(() => ({
            status: 422,
            body: {
                message:
                    'The title field must not be greater than 255 characters. (and 1 more error)',
                errors: {
                    title: [
                        'The title field must not be greater than 255 characters.',
                    ],
                    'labels.0': [
                        'The label "nope" does not exist for this project.',
                    ],
                },
            },
        }));

        await expect(
            tracker.createIssue({
                project: 'TRACK',
                title: 'x',
                template: 'Chore',
            }),
        ).rejects.toThrow(
            'The tracker rejected the input to create an issue in TRACK:\n' +
                '  title: The title field must not be greater than 255 characters.\n' +
                '  labels.0: The label "nope" does not exist for this project.',
        );
    });

    it('reports rate limiting with the wait time', async () => {
        const { client: tracker } = client(() => ({
            status: 429,
            body: { message: 'Too Many Attempts.' },
            headers: { 'Retry-After': '30' },
        }));

        await expect(tracker.listProjects()).rejects.toThrow(
            /Rate limited.*30 seconds/,
        );
    });

    it('reports a server error without dumping the body', async () => {
        const { client: tracker } = client(() => ({
            status: 500,
            body: { message: 'Server Error', trace: ['x'] },
        }));

        await expect(tracker.listProjects()).rejects.toThrow(
            'The tracker failed to list projects (HTTP 500): Server Error',
        );
    });

    it('reports an unreachable tracker', async () => {
        const tracker = new TrackerClient({
            baseUrl: BASE_URL,
            token: TOKEN,
            fetch: async () => {
                throw new TypeError('fetch failed');
            },
        });

        await expect(tracker.listProjects()).rejects.toThrow(
            'Could not reach the tracker at https://tracker.example: fetch failed',
        );
    });

    it('treats an empty success body as an error rather than crashing', async () => {
        const tracker = new TrackerClient({
            baseUrl: BASE_URL,
            token: TOKEN,
            fetch: async () => new Response('', { status: 200 }),
        });

        await expect(tracker.getIssue('TRACK-5')).rejects.toThrow(
            /empty answer/,
        );
    });

    it('names the status when an error has no message', async () => {
        const tracker = new TrackerClient({
            baseUrl: BASE_URL,
            token: TOKEN,
            fetch: async () => new Response('<html>', { status: 413 }),
        });

        await expect(tracker.listProjects()).rejects.toThrow(
            'The tracker failed to list projects (HTTP 413): HTTP 413',
        );
    });
});

describe('TrackerClient blank optional values', () => {
    it('treats a blank parent and project as absent when listing', async () => {
        const { client: tracker, calls } = client(() => ({
            body: {
                data: [],
                meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 },
            },
        }));

        await tracker.listIssues({ project: ' ', parent: '' });

        expect(calls[0]!.url.search).toBe('');
    });

    it('treats a blank parent as absent when creating', async () => {
        const { client: tracker, calls } = client(() => ({
            status: 201,
            body: createdPayload,
        }));

        await tracker.createIssue({
            project: 'TRACK',
            title: 't',
            template: 'Chore',
            parent: '',
        });

        expect(calls[0]!.json).not.toHaveProperty('parent');
    });
});

describe('TrackerClient payloads', () => {
    it('sends a trimmed title, uppercased keys and deduplicated label names', async () => {
        const { client: tracker, calls } = client(() => ({
            status: 201,
            body: createdPayload,
        }));

        await tracker.createIssue({
            project: ' track ',
            title: '  Add export  ',
            template: ' Feature request ',
            labels: ['backend', ' Backend', 'api', '', '  '],
            parent: 'track-1',
            assignee: ' Dev@Example.com ',
        });

        expect(calls[0]!.method).toBe('POST');
        expect(calls[0]!.json).toEqual({
            project: 'TRACK',
            title: 'Add export',
            template: 'Feature request',
            type: 'feature',
            labels: ['backend', 'api'],
            parent: 'TRACK-1',
            assignee: 'Dev@Example.com',
        });
    });

    it('requires a template to create', async () => {
        const { client: tracker, calls } = client();

        await expect(
            tracker.createIssue({
                project: 'TRACK',
                title: 'x',
                template: '  ',
            }),
        ).rejects.toThrow(/template/);
        expect(calls).toHaveLength(0);
    });

    it('requires source and external ref together', async () => {
        const { client: tracker, calls } = client();

        await expect(
            tracker.createIssue({
                project: 'TRACK',
                title: 'x',
                template: 'Chore',
                source: 'snag',
            }),
        ).rejects.toThrow(/together/);
        expect(calls).toHaveLength(0);
    });

    it('appends to the description with a blank line, after reading it', async () => {
        const { client: tracker, calls } = client((request) =>
            request.method === 'GET'
                ? { body: issueDetail }
                : { body: issueDetail },
        );

        await tracker.updateIssue('TRACK-5', {
            appendDescription: 'Second paragraph.',
        });

        expect(calls.map((c) => c.method)).toEqual(['GET', 'PATCH']);
        expect(calls[1]!.json).toEqual({
            description: 'First paragraph.\n\nSecond paragraph.',
        });
    });

    it('appends onto an empty description without leading blank lines', async () => {
        const { client: tracker, calls } = client((request) =>
            request.method === 'GET'
                ? { body: { ...issueDetail, description: '  \n' } }
                : { body: issueDetail },
        );

        await tracker.updateIssue('TRACK-5', {
            appendDescription: 'Only text.',
        });

        expect(calls[1]!.json).toEqual({ description: 'Only text.' });
    });

    it('sends null to unassign and to detach from the epic', async () => {
        const { client: tracker, calls } = client(() => ({
            body: issueDetail,
        }));

        await tracker.updateIssue('TRACK-5', { assignee: '', parent: null });

        expect(calls[0]!.json).toEqual({ assignee: null, parent: null });
    });

    it('sends an empty label list to clear the labels', async () => {
        const { client: tracker, calls } = client(() => ({
            body: issueDetail,
        }));

        await tracker.updateIssue('TRACK-5', { labels: [' ', ''] });

        expect(calls[0]!.json).toEqual({ labels: [] });
    });

    it('refuses an update that changes nothing', async () => {
        const { client: tracker, calls } = client();

        await expect(tracker.updateIssue('TRACK-5', {})).rejects.toThrow(
            /Nothing to change/,
        );
        expect(calls).toHaveLength(0);
    });

    it('refuses to both replace and append the description', async () => {
        const { client: tracker } = client();

        await expect(
            tracker.updateIssue('TRACK-5', {
                description: 'a',
                appendDescription: 'b',
            }),
        ).rejects.toThrow(/either/);
    });

    it('refuses a whitespace-only title on update', async () => {
        const { client: tracker } = client();

        await expect(
            tracker.updateIssue('TRACK-5', { title: ' \t ' }),
        ).rejects.toThrow(/title/);
    });

    it('moves status through the status endpoint', async () => {
        const { client: tracker, calls } = client(() => ({
            body: createdPayload,
        }));

        await tracker.setStatus('track-5', 'done');

        expect(calls[0]!.method).toBe('PATCH');
        expect(calls[0]!.url.pathname).toBe('/api/issues/TRACK-5/status');
        expect(calls[0]!.json).toEqual({ status: 'done' });
    });

    it('archives with a reason in the body', async () => {
        const { client: tracker, calls } = client(() => ({
            body: {
                identifier: 'TRACK-5',
                url: 'u',
                archived_at: 'now',
                archive_reason: 'dup',
            },
        }));

        await tracker.archiveIssue('TRACK-5', '  duplicate of TRACK-4 ');

        expect(calls[0]!.method).toBe('DELETE');
        expect(calls[0]!.url.pathname).toBe('/api/issues/TRACK-5');
        expect(calls[0]!.json).toEqual({ reason: 'duplicate of TRACK-4' });
    });

    it('only sends the filters that were given', async () => {
        const { client: tracker, calls } = client(() => ({
            body: {
                data: [],
                meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 },
            },
        }));

        await tracker.listIssues({
            project: 'track',
            search: '   ',
            assignee: 'none',
            archived: 'only',
            page: 2,
            perPage: 10,
        });

        expect(Object.fromEntries(calls[0]!.url.searchParams)).toEqual({
            project: 'TRACK',
            assignee: 'none',
            archived: 'only',
            page: '2',
            per_page: '10',
        });
    });

    it('passes a Unicode search through untouched', async () => {
        const { client: tracker, calls } = client(() => ({
            body: {
                data: [],
                meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 },
            },
        }));

        await tracker.listIssues({ search: 'café 🚀 & co' });

        expect(calls[0]!.url.searchParams.get('search')).toBe('café 🚀 & co');
    });
});
