import { describe, expect, it } from 'vitest';
import type { PullRequestSummary } from './pullRequests';
import { pullRequestLabel, pullRequestsToShow } from './pullRequests';

const recorded: PullRequestSummary = {
    repository: 'personabledevelopment/app',
    number: 58,
    url: 'https://github.com/personabledevelopment/app/pull/58',
    title: 'Add companies',
    state: 'merged',
};

describe('pullRequestsToShow', () => {
    it('shows the recorded pull requests', () => {
        expect(pullRequestsToShow([recorded], 'https://example.com')).toEqual([
            recorded,
        ]);
    });

    it('falls back to the single link, without a state', () => {
        expect(
            pullRequestsToShow(
                [],
                'https://github.com/Ezomic/Tracker/pull/138',
            ),
        ).toEqual([
            {
                repository: 'ezomic/tracker',
                number: 138,
                url: 'https://github.com/Ezomic/Tracker/pull/138',
                title: null,
                state: null,
            },
        ]);
    });

    it('keeps a link it cannot read', () => {
        expect(
            pullRequestsToShow(null, 'https://gitlab.example/merge/1'),
        ).toEqual([
            {
                repository: '',
                number: 0,
                url: 'https://gitlab.example/merge/1',
                title: null,
                state: null,
            },
        ]);
    });

    it('shows nothing without either', () => {
        expect(pullRequestsToShow(undefined, null)).toEqual([]);
        expect(pullRequestsToShow([], null)).toEqual([]);
    });
});

describe('pullRequestLabel', () => {
    it('names the repository without its owner, and the number', () => {
        expect(pullRequestLabel(recorded)).toBe('app #58');
    });

    it('is empty for a link it could not read', () => {
        expect(
            pullRequestLabel({ ...recorded, repository: '', number: 0 }),
        ).toBe('');
    });
});
