import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { runCli } from '../src/cli.js';

export interface RecordedRequest {
    method: string;
    url: URL;
    headers: Headers;
    redirect: RequestInit['redirect'];
    json: unknown;
    form: FormData | null;
}

export interface Reply {
    status?: number;
    body?: unknown;
    headers?: Record<string, string>;
}

export type Responder = (request: RecordedRequest) => Reply;

export const BASE_URL = 'https://tracker.example';
export const TOKEN = '7|test-token';

export function fakeFetch(responder: Responder = () => ({ body: {} })) {
    const calls: RecordedRequest[] = [];

    const fetch = async (
        input: string | URL | Request,
        init: RequestInit = {},
    ): Promise<Response> => {
        const body = init.body;
        const request: RecordedRequest = {
            method: init.method ?? 'GET',
            url: new URL(input instanceof Request ? input.url : input),
            headers: new Headers(init.headers),
            redirect: init.redirect,
            json: typeof body === 'string' ? JSON.parse(body) : undefined,
            form: body instanceof FormData ? body : null,
        };
        calls.push(request);

        const reply = responder(request);
        const status = reply.status ?? 200;

        if (status === 204) {
            return new Response(null, { status });
        }

        return new Response(JSON.stringify(reply.body ?? {}), {
            status,
            headers: {
                'Content-Type': 'application/json',
                ...reply.headers,
            },
        });
    };

    return { fetch: fetch as typeof globalThis.fetch, calls };
}

export function emptyHome(): string {
    return mkdtempSync(join(tmpdir(), 'tracker-cli-home-'));
}

export function tempFile(name: string, contents: string | Buffer): string {
    const dir = mkdtempSync(join(tmpdir(), 'tracker-cli-file-'));
    const path = join(dir, name);
    writeFileSync(path, contents);

    return path;
}

export async function cli(
    argv: string[],
    responder?: Responder,
    env: Record<string, string | undefined> = {
        TRACKER_URL: BASE_URL,
        TRACKER_TOKEN: TOKEN,
    },
) {
    const { fetch, calls } = fakeFetch(responder);
    let stdout = '';
    let stderr = '';

    const code = await runCli(argv, {
        env,
        home: emptyHome(),
        fetch,
        stdout: (text) => {
            stdout += text;
        },
        stderr: (text) => {
            stderr += text;
        },
    });

    return { code, stdout, stderr, calls };
}

export const issueDetail = {
    identifier: 'TRACK-5',
    number: 5,
    title: 'Fix the webhook',
    description: 'First paragraph.',
    type: 'fix',
    priority: 'high',
    status: 'in_progress',
    workflow_state: { id: 3, name: 'In Progress', category: 'started' },
    labels: ['backend', 'api'],
    branch_name: 'fix/TRACK-5-fix-the-webhook',
    github_pr_url: null,
    project: 'TRACK',
    owner: 'owner@example.com',
    assignee: 'dev@example.com',
    parent: 'TRACK-1',
    url: 'https://tracker.example/issues/TRACK-5',
    created_at: '2026-11-01T10:00:00+00:00',
    closed_at: null,
    archived_at: null,
    archive_reason: null,
    source: null,
    external_ref: null,
    external_reporter: null,
    watchers: 1,
    links: [],
};

export const createdPayload = {
    identifier: 'TRACK-6',
    url: 'https://tracker.example/issues/TRACK-6',
    title: 'Add export',
    description: null,
    branch_name: 'feature/TRACK-6-add-export',
    parent: null,
    owner: 'owner@example.com',
    assignee: null,
    source: null,
    external_ref: null,
    external_reporter: null,
};
