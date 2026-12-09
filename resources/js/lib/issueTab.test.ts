import { describe, expect, it } from 'vitest';
import { issueTabFrom, urlWithIssueTab } from './issueTab';

describe('issueTabFrom', () => {
    it('defaults to the details tab', () => {
        expect(issueTabFrom('/issues/TRACK-1', true)).toBe('details');
    });

    it('reads the AI tab from the query', () => {
        expect(issueTabFrom('/issues/TRACK-1?tab=ai', true)).toBe('ai');
    });

    it('reads the tab from an absolute URL', () => {
        expect(
            issueTabFrom(
                'https://tracker.test/issues/TRACK-1?x=1&tab=ai',
                true,
            ),
        ).toBe('ai');
    });

    it('falls back to details for an unknown tab', () => {
        expect(issueTabFrom('/issues/TRACK-1?tab=nope', true)).toBe('details');
        expect(issueTabFrom('/issues/TRACK-1?tab=', true)).toBe('details');
    });

    it('ignores the AI tab when the issue has no AI features', () => {
        expect(issueTabFrom('/issues/TRACK-1?tab=ai', false)).toBe('details');
    });
});

describe('urlWithIssueTab', () => {
    it('adds the tab to the query', () => {
        expect(urlWithIssueTab('/issues/TRACK-1', 'ai')).toBe(
            '/issues/TRACK-1?tab=ai',
        );
    });

    it('drops the parameter for the default tab', () => {
        expect(urlWithIssueTab('/issues/TRACK-1?tab=ai', 'details')).toBe(
            '/issues/TRACK-1',
        );
    });

    it('keeps other parameters and the hash', () => {
        expect(urlWithIssueTab('/issues/TRACK-1?x=1#comment-4', 'ai')).toBe(
            '/issues/TRACK-1?x=1&tab=ai#comment-4',
        );
        expect(
            urlWithIssueTab('/issues/TRACK-1?tab=ai&x=1#comment-4', 'details'),
        ).toBe('/issues/TRACK-1?x=1#comment-4');
    });

    it('returns a same-origin path for an absolute URL', () => {
        expect(
            urlWithIssueTab('https://tracker.test/issues/TRACK-1', 'ai'),
        ).toBe('/issues/TRACK-1?tab=ai');
    });

    it('replaces an existing tab rather than adding a second one', () => {
        expect(urlWithIssueTab('/issues/TRACK-1?tab=nope', 'ai')).toBe(
            '/issues/TRACK-1?tab=ai',
        );
    });
});
