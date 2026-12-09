import { afterEach, describe, expect, it, vi } from 'vitest';
import type { AgentContextResult } from './agentContext';
import { createContextDraft, requestAgentContext } from './agentContext';

function respond(status: number, body: unknown) {
    const fetchMock = vi.fn().mockResolvedValue(
        new Response(JSON.stringify(body), {
            status,
            headers: { 'Content-Type': 'application/json' },
        }),
    );
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('requestAgentContext', () => {
    it('posts the repository with the XSRF token and returns the draft', async () => {
        const fetchMock = respond(200, { context: '- Use fake data.' });

        const result = await requestAgentContext(
            '/issues/PB-1/agent/context',
            'owner/app',
            'XSRF-TOKEN=abc%3D',
        );

        expect(result).toEqual({ context: '- Use fake data.' });
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/issues/PB-1/agent/context');
        expect(init.method).toBe('POST');
        expect(init.headers['X-XSRF-TOKEN']).toBe('abc=');
        expect(JSON.parse(init.body)).toEqual({ repository: 'owner/app' });
    });

    it('keeps an empty draft as a draft', async () => {
        respond(200, { context: '' });

        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            context: '',
        });
    });

    it('gives no message for a throttled request', async () => {
        respond(429, { message: 'Too Many Attempts.' });

        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            error: null,
        });
    });

    it('passes the server message on a failure', async () => {
        respond(502, { message: 'AI could not draft.' });

        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            error: 'AI could not draft.',
        });
    });

    it('gives no message for an answer without a draft or a network failure', async () => {
        respond(200, { other: true });
        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            error: null,
        });

        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            error: null,
        });
    });
});

/** A request whose answers the test hands out one by one, per repository. */
function pending() {
    const waiting: Array<{
        repository: string;
        answer: (result: AgentContextResult) => void;
    }> = [];
    const request = vi.fn(
        (repository: string) =>
            new Promise<AgentContextResult>((answer) => {
                waiting.push({ repository, answer });
            }),
    );
    const answer = async (index: number, result: AgentContextResult) => {
        waiting[index].answer(result);
        await Promise.resolve();
        await Promise.resolve();
    };

    return { request, waiting, answer };
}

describe('createContextDraft', () => {
    it('fills an untouched box with the draft', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const done = box.draft('owner/app');
        expect(box.drafting.value).toBe(true);
        await answer(0, { context: '- Use fake data.' });
        await done;

        expect(box.text.value).toBe('- Use fake data.');
        expect(box.drafting.value).toBe(false);
    });

    it('never overwrites what the person typed, during or after a draft', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const done = box.draft('owner/app');
        box.text.value = 'My own words.';
        await answer(0, { context: '- Use fake data.' });
        await done;
        expect(box.text.value).toBe('My own words.');

        await box.draft('owner/site');
        expect(request).toHaveBeenCalledTimes(1);
        expect(box.text.value).toBe('My own words.');
    });

    it('drafts for the repository picked mid-draft, and drops the older answer', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        const second = box.draft('owner/site');
        await answer(0, { context: '- App part.' });
        await first;
        expect(box.text.value).toBe('');
        expect(box.drafting.value).toBe(true);

        await answer(1, { context: '- Site part.' });
        await second;
        expect(box.text.value).toBe('- Site part.');
        expect(box.drafting.value).toBe(false);
    });

    it("empties another repository's draft before asking for the new one", async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { context: '- App part.' });
        await first;
        const second = box.draft('owner/site');
        expect(box.text.value).toBe('');

        await answer(1, { error: 'AI could not draft.' });
        await second;
        expect(box.text.value).toBe('');
        expect(box.failed.value).toBe(true);
        expect(box.message.value).toBe('AI could not draft.');
    });

    it('asks only once for a repository whose draft the box holds, but again after a failure', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { error: null });
        await first;
        expect(box.failed.value).toBe(true);
        expect(box.message.value).toBeNull();

        const second = box.draft('owner/app');
        await answer(1, { context: '- App part.' });
        await second;
        await box.draft('owner/app');

        expect(request).toHaveBeenCalledTimes(2);
        expect(box.failed.value).toBe(false);
    });

    it('ignores a draft that arrives after a start, and drafts afresh next time', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const done = box.draft('owner/app');
        box.stop();
        expect(box.drafting.value).toBe(false);
        box.clear();
        await answer(0, { context: '- Too late.' });
        await done;
        expect(box.text.value).toBe('');

        const next = box.draft('owner/app');
        await answer(1, { context: '- Fresh.' });
        await next;
        expect(box.text.value).toBe('- Fresh.');
    });
});
