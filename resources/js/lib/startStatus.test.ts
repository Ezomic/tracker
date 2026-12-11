import { describe, expect, it } from 'vitest';
import {
    byReadinessScore,
    byStartStatus,
    cannotStart,
    startStatus,
} from './startStatus';

const card = (fields: Record<string, unknown> = {}) => ({
    id: '',
    status: 'backlog' as const,
    archivedAt: null,
    childrenCount: 0,
    ready: false,
    readinessCanStart: true,
    blockedBy: [] as string[],
    readinessScore: null as number | null,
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

describe('byStartStatus', () => {
    it('puts startable cards first, needs-info above unchecked, blocked last', () => {
        const cards = [
            card({ id: 'a', readinessCanStart: false }),
            card({ id: 'b' }),
            card({ id: 'c', blockedBy: ['PB-1'] }),
            card({ id: 'd', ready: null }),
            card({ id: 'e', ready: true }),
            card({ id: 'f', readinessCanStart: false }),
            card({ id: 'g', blockedBy: ['PB-2'], readinessCanStart: false }),
        ];

        expect(byStartStatus(cards).map((c) => c.id)).toEqual([
            'b',
            'e',
            'a',
            'f',
            'd',
            'c',
            'g',
        ]);
    });

    it('leaves a lane the question does not apply to as it is', () => {
        const cards = ['x', 'y', 'z'].map((id) =>
            card({ id, status: 'in_progress' }),
        );

        expect(byStartStatus(cards).map((c) => c.id)).toEqual(['x', 'y', 'z']);
    });

    it('does not change the list it is given', () => {
        const cards = [
            card({ id: 'a', blockedBy: ['PB-1'] }),
            card({ id: 'b' }),
        ];

        byStartStatus(cards);

        expect(cards.map((c) => c.id)).toEqual(['a', 'b']);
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

describe('byReadinessScore', () => {
    it('puts the highest score first and cards without one last', () => {
        const cards = [
            card({ id: 'a', readinessScore: 40 }),
            card({ id: 'b' }),
            card({ id: 'c', readinessScore: 90 }),
            card({ id: 'd', readinessScore: 0 }),
            card({ id: 'e', readinessScore: 65 }),
        ];

        expect(byReadinessScore(cards).map((c) => c.id)).toEqual([
            'c',
            'e',
            'a',
            'd',
            'b',
        ]);
    });

    it('keeps the start order, then the lane order, for equal scores', () => {
        const cards = [
            card({ id: 'a', readinessScore: 70, blockedBy: ['PB-1'] }),
            card({ id: 'b', readinessScore: 70, readinessCanStart: false }),
            card({ id: 'c', readinessScore: 70 }),
            card({ id: 'd', readinessScore: 70 }),
        ];

        expect(byReadinessScore(cards).map((c) => c.id)).toEqual([
            'c',
            'd',
            'b',
            'a',
        ]);
    });
});
