import { afterEach, describe, expect, it, vi } from 'vitest';
import type { AgentContextResult } from './agentContext';
import {
    createContextDraft,
    gainMessage,
    openBlockers,
    requestAgentContext,
} from './agentContext';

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

        expect(result).toEqual({ context: '- Use fake data.', gain: null });
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/issues/PB-1/agent/context');
        expect(init.method).toBe('POST');
        expect(init.headers['X-XSRF-TOKEN']).toBe('abc=');
        expect(JSON.parse(init.body)).toEqual({ repository: 'owner/app' });
    });

    it('asks for a clean run only when asked to', async () => {
        const fetchMock = respond(200, { context: '- Start over.' });

        await requestAgentContext('/u', 'owner/app', '', true);

        expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({
            repository: 'owner/app',
            clean: true,
        });
    });

    it('keeps an empty draft as a draft', async () => {
        respond(200, { context: '' });

        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            context: '',
            gain: null,
        });
    });

    it('reads the readiness score now and with the draft', async () => {
        respond(200, { context: '- A.', score_before: 57, score_after: 86 });
        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            context: '- A.',
            gain: { before: 57, after: 86 },
        });

        respond(200, {
            context: '- A.',
            score_before: null,
            score_after: null,
        });
        expect(await requestAgentContext('/u', 'owner/app', '')).toEqual({
            context: '- A.',
            gain: null,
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
    it('drafts again for a clean run, and not again for the same kind of run', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { context: '- Build on it.', gain: null });
        await first;
        const second = box.draft('owner/app', true);
        expect(box.text.value).toBe('');
        await answer(1, { context: '- Start over.', gain: null });
        await second;
        await box.draft('owner/app', true);

        expect(request).toHaveBeenCalledTimes(2);
        expect(request).toHaveBeenNthCalledWith(1, 'owner/app', false);
        expect(request).toHaveBeenNthCalledWith(2, 'owner/app', true);
        expect(box.text.value).toBe('- Start over.');
    });

    it('fills an untouched box with the draft', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const done = box.draft('owner/app');
        expect(box.drafting.value).toBe(true);
        await answer(0, { context: '- Use fake data.', gain: null });
        await done;

        expect(box.text.value).toBe('- Use fake data.');
        expect(box.drafting.value).toBe(false);
    });

    it('never overwrites what the person typed, during or after a draft', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const done = box.draft('owner/app');
        box.text.value = 'My own words.';
        await answer(0, { context: '- Use fake data.', gain: null });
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
        await answer(0, { context: '- App part.', gain: null });
        await first;
        expect(box.text.value).toBe('');
        expect(box.drafting.value).toBe(true);

        await answer(1, { context: '- Site part.', gain: null });
        await second;
        expect(box.text.value).toBe('- Site part.');
        expect(box.drafting.value).toBe(false);
    });

    it("empties another repository's draft before asking for the new one", async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { context: '- App part.', gain: null });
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
        await answer(1, { context: '- App part.', gain: null });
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
        await answer(0, { context: '- Too late.', gain: null });
        await done;
        expect(box.text.value).toBe('');

        const next = box.draft('owner/app');
        await answer(1, { context: '- Fresh.', gain: null });
        await next;
        expect(box.text.value).toBe('- Fresh.');
    });

    it('keeps the readiness gain with its draft, and says when the box was edited', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, {
            context: '- App part.',
            gain: { before: 57, after: 86 },
        });
        await first;
        expect(box.gain.value).toEqual({ before: 57, after: 86 });
        expect(box.edited.value).toBe(false);

        box.text.value = '- App part, edited.';
        expect(box.edited.value).toBe(true);
        expect(box.gain.value).toEqual({ before: 57, after: 86 });

        box.clear();
        expect(box.gain.value).toBeNull();
        expect(box.edited.value).toBe(false);
    });

    it('is not edited after a start that followed emptying the box', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { context: '- App.', gain: { before: 50, after: 75 } });
        await first;
        box.text.value = '';
        expect(box.edited.value).toBe(true);

        box.clear();
        expect(box.edited.value).toBe(false);
    });

    it('drops the gain of another repository while drafting the new one', async () => {
        const { request, answer } = pending();
        const box = createContextDraft(request);

        const first = box.draft('owner/app');
        await answer(0, { context: '- App.', gain: { before: 50, after: 75 } });
        await first;
        void box.draft('owner/site');

        expect(box.gain.value).toBeNull();
    });
});

describe('openBlockers', () => {
    const issue = (identifier: string, status: string) => ({
        identifier,
        title: `Ticket ${identifier}`,
        status,
    });

    it('lists only blocking tickets that are not done, in link order', () => {
        expect(
            openBlockers([
                { relation: 'blocked_by', issue: issue('PB-30', 'in_review') },
                { relation: 'blocked_by', issue: issue('PB-29', 'done') },
                { relation: 'blocks', issue: issue('PB-32', 'backlog') },
                { relation: 'relates_to', issue: issue('PB-16', 'backlog') },
                { relation: 'blocked_by', issue: issue('PB-31', 'backlog') },
            ]),
        ).toEqual([issue('PB-30', 'in_review'), issue('PB-31', 'backlog')]);
    });

    it('is empty without links', () => {
        expect(openBlockers([])).toEqual([]);
    });
});

describe('gainMessage', () => {
    it('names both scores and the rise when the draft raises readiness', () => {
        expect(gainMessage({ before: 64, after: 86 })).toEqual({
            key: 'agent.readinessGain',
            params: { before: 64, after: 86, added: 22 },
        });
    });

    it('says the score stays when the draft adds nothing', () => {
        expect(gainMessage({ before: 75, after: 75 })).toEqual({
            key: 'agent.readinessSame',
            params: { score: 75 },
        });
    });
});
