import { afterEach, describe, expect, it, vi } from 'vitest';
import { requestImprovement } from './issueImprove';

function answer(status: number, body: unknown): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('requestImprovement', () => {
    it('returns the proposed description', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(answer(200, { description: 'Better.' })),
        );

        expect(
            await requestImprovement('/improve', null, 'XSRF-TOKEN=abc'),
        ).toEqual({ description: 'Better.' });
    });

    it('sends a body as JSON when given one, and none otherwise', async () => {
        const fetch = vi
            .fn()
            .mockResolvedValue(answer(200, { description: 'Folded.' }));
        vi.stubGlobal('fetch', fetch);

        await requestImprovement(
            '/answers',
            { description: 'Text', answers: [] },
            'XSRF-TOKEN=abc',
        );
        await requestImprovement('/improve', null, 'XSRF-TOKEN=abc');

        expect(fetch.mock.calls[0][1].body).toBe(
            '{"description":"Text","answers":[]}',
        );
        expect(fetch.mock.calls[0][1].headers['Content-Type']).toBe(
            'application/json',
        );
        expect(fetch.mock.calls[1][1].body).toBeUndefined();
        expect(fetch.mock.calls[1][1].headers['Content-Type']).toBeUndefined();
    });

    it('passes the server message on a failure', async () => {
        vi.stubGlobal(
            'fetch',
            vi
                .fn()
                .mockResolvedValue(answer(502, { message: 'Claude failed.' })),
        );

        expect(await requestImprovement('/improve', null, '')).toEqual({
            error: 'Claude failed.',
        });
    });

    it('returns an error without a message on a failure without one, or a network error', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(answer(429, {})));
        expect(await requestImprovement('/improve', null, '')).toEqual({
            error: null,
        });

        vi.stubGlobal(
            'fetch',
            vi.fn().mockRejectedValue(new TypeError('offline')),
        );
        expect(await requestImprovement('/improve', null, '')).toEqual({
            error: null,
        });
    });
});
