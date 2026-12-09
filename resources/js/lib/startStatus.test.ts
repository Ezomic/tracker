import { describe, expect, it } from 'vitest';
import { cannotStart, startStatus, startableFirst } from './startStatus';

const card = (fields: Record<string, unknown> = {}) => ({
    id: '',
    status: 'backlog' as const,
    archivedAt: null,
    childrenCount: 0,
    ready: false,
    readinessCanStart: true,
    blockedBy: [] as string[],
    ...fields,
});

describe('startStatus', () => {
    it('can start a checked backlog ticket that may start or is ready', () => {
        expect(startStatus(card())).toBe('start');
        expect(
            startStatus(card({ ready: true, readinessCanStart: false })),
        ).toBe('start');
    });

    it('asks for info when the check says it cannot start', () => {
        expect(startStatus(card({ readinessCanStart: false }))).toBe('info');
        expect(startStatus(card({ readinessCanStart: null }))).toBe('info');
    });

    it('waits on an open blocker, checked or not', () => {
        expect(startStatus(card({ blockedBy: ['PB-30'] }))).toBe('blocked');
        expect(startStatus(card({ ready: null, blockedBy: ['PB-30'] }))).toBe(
            'blocked',
        );
    });

    it('has nothing to say outside the backlog, for archived cards, epics and unchecked tickets', () => {
        expect(startStatus(card({ status: 'in_progress' }))).toBeNull();
        expect(startStatus(card({ archivedAt: '2026-12-09' }))).toBeNull();
        expect(startStatus(card({ childrenCount: 2 }))).toBeNull();
        expect(startStatus(card({ ready: null }))).toBeNull();
        expect(
            startStatus(card({ ready: undefined, blockedBy: null })),
        ).toBeNull();
    });
});

describe('startableFirst', () => {
    it('moves startable cards up and keeps the order within each group', () => {
        const cards = [
            card({ id: 'a', readinessCanStart: false }),
            card({ id: 'b' }),
            card({ id: 'c', blockedBy: ['PB-1'] }),
            card({ id: 'd', ready: null }),
            card({ id: 'e', ready: true }),
        ];

        expect(startableFirst(cards).map((c) => c.id)).toEqual([
            'b',
            'e',
            'a',
            'c',
            'd',
        ]);
    });
});

describe('cannotStart', () => {
    it('dims blocked and needs-info cards only', () => {
        expect(cannotStart(card({ blockedBy: ['PB-1'] }))).toBe(true);
        expect(cannotStart(card({ readinessCanStart: false }))).toBe(true);
        expect(cannotStart(card())).toBe(false);
        expect(cannotStart(card({ ready: null }))).toBe(false);
        expect(cannotStart(card({ status: 'done' }))).toBe(false);
    });
});
