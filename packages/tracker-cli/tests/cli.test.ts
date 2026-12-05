import { truncateSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { cli, createdPayload, issueDetail, tempFile } from './helpers.js';

const page = (data: unknown[], meta = {}) => ({
    body: {
        data,
        meta: {
            total: data.length,
            per_page: 50,
            current_page: 1,
            last_page: 1,
            ...meta,
        },
    },
});

const summary = {
    identifier: 'TRACK-5',
    title: 'Fix the webhook',
    type: 'fix',
    status: 'in_progress',
    workflow_state: null,
    priority: 'high',
    project: 'TRACK',
    parent: null,
    assignee: null,
    labels: ['backend'],
    url: 'https://tracker.example/issues/TRACK-5',
    created_at: '2026-11-01T10:00:00+00:00',
    closed_at: null,
    archived_at: null,
    source: null,
};

describe('tracker (general)', () => {
    it('prints help and exits 0', async () => {
        const result = await cli(['--help']);

        expect(result.code).toBe(0);
        expect(result.stdout).toContain('tracker create');
        expect(result.calls).toHaveLength(0);
    });

    it('rejects an unknown command with exit code 2', async () => {
        const result = await cli(['frobnicate']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('Unknown command "frobnicate"');
    });

    it('rejects an unknown option', async () => {
        const result = await cli(['projects', '--nope']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('--nope');
    });

    it('fails with exit code 1 and a config message when no URL is set', async () => {
        const result = await cli(['projects'], undefined, {
            TRACKER_TOKEN: 't',
        });

        expect(result.code).toBe(1);
        expect(result.stderr).toContain('TRACKER_URL');
        expect(result.calls).toHaveLength(0);
    });
});

describe('tracker discovery commands', () => {
    it('lists projects', async () => {
        const result = await cli(['projects'], () => ({
            body: [
                { key: 'THI', name: 'Thijssen', archived_at: null },
                { key: 'TRACK', name: 'Tracker', archived_at: null },
            ],
        }));

        expect(result.code).toBe(0);
        expect(result.stdout).toBe('THI    Thijssen\nTRACK  Tracker\n');
    });

    it('prints the raw API response with --json', async () => {
        const projects = [{ key: 'TRACK', name: 'Tracker', archived_at: null }];
        const result = await cli(['projects', '--json'], () => ({
            body: projects,
        }));

        expect(JSON.parse(result.stdout)).toEqual(projects);
    });

    it('lists templates for a lowercase project key', async () => {
        const result = await cli(['templates', '--project', 'thi'], () => ({
            body: [
                {
                    name: 'Bug report',
                    type: 'fix',
                    priority: 'high',
                    labels: ['backend'],
                },
                { name: 'Chore', type: null, priority: null, labels: [] },
            ],
        }));

        expect(result.calls[0]!.url.search).toBe('?project=THI');
        expect(result.stdout).toBe(
            'Bug report  fix  high  backend\nChore       -    -     -\n',
        );
    });

    it('says when there are no labels', async () => {
        const result = await cli(['labels'], () => ({ body: [] }));

        expect(result.stdout).toContain('No labels found');
    });

    it('needs --project to list members', async () => {
        const result = await cli(['members']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('--project');
        expect(result.calls).toHaveLength(0);
    });

    it('lists members', async () => {
        const result = await cli(['members', '--project', 'TRACK'], () => ({
            body: [{ name: 'Dev', email: 'dev@example.com' }],
        }));

        expect(result.calls[0]!.url.pathname).toBe('/api/members');
        expect(result.stdout).toBe('dev@example.com  Dev\n');
    });
});

describe('tracker create', () => {
    const required = [
        'create',
        '--project',
        'track',
        '--title',
        'Add export',
        '--template',
        'Feature request',
    ];

    it('needs project, title and template, and lists what is missing', async () => {
        const result = await cli(['create', '--title', 'x']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('--project');
        expect(result.stderr).toContain('--template');
        expect(result.calls).toHaveLength(0);
    });

    it('rejects a whitespace-only title', async () => {
        const result = await cli([
            'create',
            '--project',
            'TRACK',
            '--title',
            '   ',
            '--template',
            'Chore',
        ]);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('title');
        expect(result.calls).toHaveLength(0);
    });

    it('creates with every option and prints a readable summary', async () => {
        const result = await cli(
            [
                ...required,
                '--type',
                'fix',
                '--priority',
                'HIGH',
                '--labels',
                'backend, api,backend,,',
                '--assignee',
                'dev@example.com',
                '--parent',
                'track-1',
                '--description',
                'Body text',
                '--source',
                'snag',
                '--external-ref',
                'abc-1',
            ],
            () => ({ status: 201, body: createdPayload }),
        );

        expect(result.code).toBe(0);
        expect(result.calls[0]!.json).toEqual({
            project: 'TRACK',
            title: 'Add export',
            template: 'Feature request',
            type: 'fix',
            priority: 'high',
            labels: ['backend', 'api'],
            assignee: 'dev@example.com',
            parent: 'TRACK-1',
            description: 'Body text',
            source: 'snag',
            external_ref: 'abc-1',
        });
        expect(result.stdout).toBe(
            'Created TRACK-6: Add export\n' +
                'URL:    https://tracker.example/issues/TRACK-6\n' +
                'Branch: feature/TRACK-6-add-export\n',
        );
    });

    it('defaults the type to feature', async () => {
        const result = await cli(required, () => ({
            status: 201,
            body: createdPayload,
        }));

        expect((result.calls[0]!.json as { type: string }).type).toBe(
            'feature',
        );
    });

    it('rejects an unknown priority locally', async () => {
        const result = await cli([...required, '--priority', 'critical']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('none, low, medium, high, urgent');
    });

    it('needs --source and --external-ref together', async () => {
        const result = await cli([...required, '--source', 'snag']);

        expect(result.code).toBe(2);
        expect(result.calls).toHaveLength(0);
    });

    it('passes a Unicode title through unchanged', async () => {
        const result = await cli(
            [
                'create',
                '--project',
                'TRACK',
                '--title',
                'Ünïcødé 🚀 title',
                '--template',
                'Chore',
            ],
            () => ({ status: 201, body: createdPayload }),
        );

        expect((result.calls[0]!.json as { title: string }).title).toBe(
            'Ünïcødé 🚀 title',
        );
    });

    it('shows the API validation messages for a title that is too long', async () => {
        const result = await cli(
            [
                'create',
                '--project',
                'TRACK',
                '--title',
                'x'.repeat(300),
                '--template',
                'Chore',
            ],
            () => ({
                status: 422,
                body: {
                    message: 'invalid',
                    errors: {
                        title: [
                            'The title field must not be greater than 255 characters.',
                        ],
                    },
                },
            }),
        );

        expect(result.code).toBe(1);
        expect(result.stderr).toContain(
            'title: The title field must not be greater than 255 characters.',
        );
    });

    it('prints JSON with the attachment names', async () => {
        const file = tempFile('notes.txt', 'hello');
        const result = await cli(
            [...required, '--attach', file, '--json'],
            (request) =>
                request.url.pathname.endsWith('/attachments')
                    ? {
                          status: 201,
                          body: { id: 1, name: 'notes.txt', size: 5 },
                      }
                    : { status: 201, body: createdPayload },
        );

        expect(result.code).toBe(0);
        expect(JSON.parse(result.stdout)).toEqual({
            ...createdPayload,
            attachments: ['notes.txt'],
        });
        const upload = result.calls[1]!;
        expect(upload.url.pathname).toBe('/api/issues/TRACK-6/attachments');
        expect((upload.form!.get('file') as File).name).toBe('notes.txt');
    });

    it('checks attachments before filing anything', async () => {
        const result = await cli([
            ...required,
            '--attach',
            '/definitely/not/here.png',
        ]);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('no such file');
        expect(result.calls).toHaveLength(0);
    });

    it('refuses a file over 20 MB before filing anything', async () => {
        const file = tempFile('big.bin', '');
        truncateSync(file, 20 * 1024 * 1024 + 1);

        const result = await cli([...required, '--attach', file]);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain('20 MB');
        expect(result.calls).toHaveLength(0);
    });

    it('accepts a file of exactly 20 MB', async () => {
        const file = tempFile('edge.bin', '');
        truncateSync(file, 20 * 1024 * 1024);

        const result = await cli(['attach', 'TRACK-5', file], () => ({
            status: 201,
            body: { id: 1, name: 'edge.bin' },
        }));

        expect(result.code).toBe(0);
    });

    it('still names the new issue when an upload fails after filing', async () => {
        const file = tempFile('notes.txt', 'hello');
        const result = await cli([...required, '--attach', file], (request) =>
            request.url.pathname.endsWith('/attachments')
                ? { status: 500, body: { message: 'Server Error' } }
                : { status: 201, body: createdPayload },
        );

        expect(result.code).toBe(1);
        expect(result.stdout).toContain('Created TRACK-6: Add export');
        expect(result.stderr).toContain(
            'TRACK-6 was created, but attaching failed:',
        );
    });

    it('refuses a directory as an attachment', async () => {
        const file = tempFile('x.txt', 'x');
        const result = await cli([
            ...required,
            '--attach',
            file.replace(/[\\/]x\.txt$/, ''),
        ]);

        expect(result.code).toBe(2);
        expect(result.calls).toHaveLength(0);
    });
});

describe('tracker issues', () => {
    it('maps every filter onto the query string', async () => {
        const result = await cli(
            [
                'issues',
                '--project',
                'track',
                '--search',
                'webhook',
                '--status',
                'in_review',
                '--type',
                'fix',
                '--priority',
                'urgent',
                '--label',
                'backend',
                '--assignee',
                'none',
                '--parent',
                'track-1',
                '--source',
                'snag',
                '--archived',
                'include',
                '--page',
                '2',
                '--per-page',
                '25',
            ],
            () => page([summary]),
        );

        expect(result.code).toBe(0);
        expect(Object.fromEntries(result.calls[0]!.url.searchParams)).toEqual({
            project: 'TRACK',
            search: 'webhook',
            status: 'in_review',
            type: 'fix',
            priority: 'urgent',
            label: 'backend',
            assignee: 'none',
            parent: 'TRACK-1',
            source: 'snag',
            archived: 'include',
            page: '2',
            per_page: '25',
        });
        expect(result.stdout).toBe(
            'TRACK-5  in_progress  fix  high  -  backend  Fix the webhook\n',
        );
    });

    it.each(['abc', '1.5', '-1', '0', ''])(
        'rejects --per-page %j locally',
        async (value) => {
            const result = await cli(['issues', '--per-page', value]);

            expect(result.code).toBe(2);
            expect(result.calls).toHaveLength(0);
        },
    );

    it('leaves the upper bound of --per-page to the API', async () => {
        const result = await cli(['issues', '--per-page', '500'], () => ({
            status: 422,
            body: {
                message: 'x',
                errors: {
                    per_page: [
                        'The per page field must not be greater than 200.',
                    ],
                },
            },
        }));

        expect(result.code).toBe(1);
        expect(result.stderr).toContain(
            'per_page: The per page field must not be greater than 200.',
        );
    });

    it('rejects an unknown --archived mode', async () => {
        const result = await cli(['issues', '--archived', 'all']);

        expect(result.code).toBe(2);
    });

    it('notes on stderr when more matched than were shown', async () => {
        const result = await cli(['issues'], () =>
            page([summary], { total: 120, current_page: 1, last_page: 3 }),
        );

        expect(result.stderr).toContain('1 of 120 (page 1 of 3)');
    });

    it('says when nothing matched', async () => {
        const result = await cli(['issues', '--search', 'zzz'], () => page([]));

        expect(result.stdout).toBe('No issues matched.\n');
    });
});

describe('tracker on one issue', () => {
    it('shows an issue readably', async () => {
        const result = await cli(['show', 'track-5'], () => ({
            body: issueDetail,
        }));

        expect(result.code).toBe(0);
        expect(result.calls[0]!.url.pathname).toBe('/api/issues/TRACK-5');
        expect(result.stdout).toContain('TRACK-5  Fix the webhook');
        expect(result.stdout).toContain('Status:   In Progress (in_progress)');
        expect(result.stdout).toContain('Labels:   backend, api');
        expect(result.stdout).toContain('First paragraph.');
    });

    it('explains a 404 for an issue in another organisation', async () => {
        const result = await cli(['show', 'OTHER-1'], () => ({
            status: 404,
            body: {
                message: 'No query results for model [App\\Models\\Issue].',
            },
        }));

        expect(result.code).toBe(1);
        expect(result.stderr).toBe(
            'Could not show OTHER-1: it does not exist, or this token cannot see it.\n',
        );
    });

    it('rejects a malformed identifier', async () => {
        const result = await cli(['show', 'bulk']);

        expect(result.code).toBe(2);
        expect(result.calls).toHaveLength(0);
    });

    it('changes status', async () => {
        const result = await cli(['status', 'track-5', 'Done'], () => ({
            body: createdPayload,
        }));

        expect(result.code).toBe(0);
        expect(result.calls[0]!.json).toEqual({ status: 'done' });
        expect(result.stdout).toBe('TRACK-5 is now done.\n');
    });

    it('rejects an unknown status', async () => {
        const result = await cli(['status', 'TRACK-5', 'closed']);

        expect(result.code).toBe(2);
        expect(result.stderr).toContain(
            'backlog, in_progress, in_review, done',
        );
    });

    it('edits several fields in one call', async () => {
        const result = await cli(
            [
                'edit',
                'TRACK-5',
                '--title',
                ' New title ',
                '--type',
                'feature',
                '--priority',
                'low',
                '--labels',
                'api, API',
                '--assignee',
                '',
                '--parent',
                '',
            ],
            () => ({ body: issueDetail }),
        );

        expect(result.code).toBe(0);
        expect(result.calls[0]!.json).toEqual({
            title: 'New title',
            type: 'feature',
            priority: 'low',
            labels: ['api'],
            assignee: null,
            parent: null,
        });
        expect(result.stdout).toBe(
            'Updated TRACK-5: assignee, labels, parent, priority, title, type.\n',
        );
    });

    it('replaces the description', async () => {
        const result = await cli(
            ['edit', 'TRACK-5', '--description', 'New body'],
            () => ({ body: issueDetail }),
        );

        expect(result.calls[0]!.json).toEqual({ description: 'New body' });
    });

    it('appends to the description', async () => {
        const result = await cli(
            ['edit', 'TRACK-5', '--append-description', 'More.'],
            () => ({
                body: issueDetail,
            }),
        );

        expect(result.calls[1]!.json).toEqual({
            description: 'First paragraph.\n\nMore.',
        });
    });

    it('needs at least one change', async () => {
        const result = await cli(['edit', 'TRACK-5']);

        expect(result.code).toBe(2);
        expect(result.calls).toHaveLength(0);
    });

    it('explains a 403 from a service-account token', async () => {
        const result = await cli(['edit', 'TRACK-5', '--title', 'x'], () => ({
            status: 403,
            body: {
                message: 'Service accounts may only read and file issues.',
            },
        }));

        expect(result.code).toBe(1);
        expect(result.stderr).toBe(
            'Not allowed to edit TRACK-5: Service accounts may only read and file issues.\n',
        );
    });

    it('comments', async () => {
        const result = await cli(
            ['comment', 'TRACK-5', 'Blocked on the ID grant.'],
            () => ({
                status: 201,
                body: {
                    id: 55,
                    body: 'Blocked on the ID grant.',
                    user: 'Dev',
                    createdAt: 'x',
                },
            }),
        );

        expect(result.calls[0]!.json).toEqual({
            body: 'Blocked on the ID grant.',
        });
        expect(result.stdout).toBe('Commented on TRACK-5 (comment 55).\n');
    });

    it('refuses a whitespace-only comment', async () => {
        const result = await cli(['comment', 'TRACK-5', '  \n ']);

        expect(result.code).toBe(2);
        expect(result.calls).toHaveLength(0);
    });

    it('lists comments', async () => {
        const result = await cli(['comments', 'TRACK-5'], () => ({
            body: [
                {
                    id: 1,
                    body: 'Hi',
                    user: 'Dev',
                    createdAt: '2026-11-01T10:00:00+00:00',
                    editedAt: null,
                },
            ],
        }));

        expect(result.stdout).toBe('2026-11-01T10:00:00+00:00  Dev\n  Hi\n');
    });

    it('attaches several files to an existing issue', async () => {
        const a = tempFile('a.png', 'a');
        const b = tempFile("rés'umé (2).txt", 'b');
        const result = await cli(['attach', 'TRACK-5', a, b], (request) => ({
            status: 201,
            body: { id: 1, name: (request.form!.get('file') as File).name },
        }));

        expect(result.code).toBe(0);
        expect(result.calls).toHaveLength(2);
        expect(result.stdout).toBe(
            "Attached to TRACK-5: a.png, rés'umé (2).txt\n",
        );
    });

    it('needs at least one file to attach', async () => {
        const result = await cli(['attach', 'TRACK-5']);

        expect(result.code).toBe(2);
    });

    it('archives with a reason', async () => {
        const result = await cli(
            ['archive', 'TRACK-5', '--reason', 'duplicate of TRACK-4'],
            () => ({
                body: {
                    identifier: 'TRACK-5',
                    url: 'u',
                    archived_at: '2026-11-30T10:00:00+00:00',
                    archive_reason: 'duplicate of TRACK-4',
                },
            }),
        );

        expect(result.calls[0]!.method).toBe('DELETE');
        expect(result.calls[0]!.json).toEqual({
            reason: 'duplicate of TRACK-4',
        });
        expect(result.stdout).toBe(
            'Archived TRACK-5 (duplicate of TRACK-4).\n',
        );
    });

    it('unarchives', async () => {
        const result = await cli(['unarchive', 'TRACK-5'], () => ({
            body: { identifier: 'TRACK-5', url: 'u', archived_at: null },
        }));

        expect(result.calls[0]!.method).toBe('POST');
        expect(result.calls[0]!.url.pathname).toBe(
            '/api/issues/TRACK-5/restore',
        );
        expect(result.stdout).toBe('Restored TRACK-5.\n');
    });
});
