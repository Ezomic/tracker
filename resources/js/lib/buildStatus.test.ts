import { describe, expect, it, vi } from 'vitest';
import {
    badgeLive,
    badgeTone,
    formatMinutes,
    minutesSince,
    pollWhileVisible,
    runClock,
    runnerState,
    runTarget,
} from './buildStatus';
import type { BuildRunner } from './buildStatus';

const runner = (online: boolean, busy: boolean): BuildRunner => ({
    id: 1,
    name: 'ci-org-1',
    scope: 'organization',
    online,
    busy,
    labels: [],
    job: null,
});

describe('runnerState', () => {
    it('reads offline before busy', () => {
        expect(runnerState(runner(false, true))).toBe('offline');
        expect(runnerState(runner(true, true))).toBe('busy');
        expect(runnerState(runner(true, false))).toBe('idle');
    });
});

describe('minutesSince', () => {
    const now = Date.parse('2026-12-17T10:30:00Z');

    it('counts whole minutes', () => {
        expect(minutesSince('2026-12-17T10:00:30Z', now)).toBe(29);
    });

    it('never goes below zero for a clock running ahead', () => {
        expect(minutesSince('2026-12-17T10:31:00Z', now)).toBe(0);
    });

    it('is null without a usable time', () => {
        expect(minutesSince(null, now)).toBeNull();
        expect(minutesSince('soon', now)).toBeNull();
    });
});

describe('formatMinutes', () => {
    it('shows minutes under an hour and hours with padded minutes above', () => {
        expect(formatMinutes(0)).toBe('0 min');
        expect(formatMinutes(59)).toBe('59 min');
        expect(formatMinutes(60)).toBe('1 h 00 min');
        expect(formatMinutes(125)).toBe('2 h 05 min');
    });
});

describe('runClock', () => {
    const now = Date.parse('2026-12-17T10:30:00Z');

    it('times a running run from its start', () => {
        expect(
            runClock(
                {
                    status: 'in_progress',
                    createdAt: '2026-12-17T10:00:00Z',
                    startedAt: '2026-12-17T10:20:00Z',
                },
                now,
            ),
        ).toEqual({ kind: 'running', minutes: 10 });
    });

    it('times a run that has not started from its creation', () => {
        expect(
            runClock(
                {
                    status: 'pending',
                    createdAt: '2026-12-17T10:00:00Z',
                    startedAt: '2026-12-17T10:20:00Z',
                },
                now,
            ),
        ).toEqual({ kind: 'waiting', minutes: 30 });
    });

    it('falls back to the creation time when a running run has no start', () => {
        expect(
            runClock(
                {
                    status: 'in_progress',
                    createdAt: '2026-12-17T10:00:00Z',
                    startedAt: null,
                },
                now,
            ).minutes,
        ).toBe(30);
    });
});

describe('runTarget', () => {
    it('names the first pull request, or none', () => {
        expect(
            runTarget({ branch: 'feature/PB-1-x', pullRequests: [7, 8] }),
        ).toEqual({ branch: 'feature/PB-1-x', pullRequest: 7 });
        expect(
            runTarget({ branch: 'main', pullRequests: [] }).pullRequest,
        ).toBeNull();
    });
});

describe('badges', () => {
    it('pulses only while something is going on', () => {
        expect(badgeLive('agent_running')).toBe(true);
        expect(badgeLive('ci_queued')).toBe(true);
        expect(badgeLive('ci_green')).toBe(false);
        expect(badgeLive('ci_failed')).toBe(false);
    });

    it('colours agent, green, failed and waiting apart', () => {
        const tones = new Set(
            (
                [
                    'agent_running',
                    'ci_green',
                    'ci_failed',
                    'ci_running',
                ] as const
            ).map(badgeTone),
        );

        expect(tones.size).toBe(4);
        expect(badgeTone('agent_queued')).toBe(badgeTone('agent_running'));
        expect(badgeTone('ci_queued')).toBe(badgeTone('ci_running'));
    });
});

describe('pollWhileVisible', () => {
    it('ticks only while visible, again on becoming visible, and stops', () => {
        vi.useFakeTimers();
        let state: DocumentVisibilityState = 'visible';
        const listeners: Array<() => void> = [];
        const doc = {
            get visibilityState() {
                return state;
            },
            addEventListener: (_: string, fn: () => void) => listeners.push(fn),
            removeEventListener: (_: string, fn: () => void) =>
                listeners.splice(listeners.indexOf(fn), 1),
        } as unknown as Document;
        const tick = vi.fn();

        const stop = pollWhileVisible(tick, 30, doc);
        vi.advanceTimersByTime(30000);
        expect(tick).toHaveBeenCalledTimes(1);

        state = 'hidden';
        vi.advanceTimersByTime(60000);
        expect(tick).toHaveBeenCalledTimes(1);

        state = 'visible';
        listeners.forEach((fn) => fn());
        expect(tick).toHaveBeenCalledTimes(2);

        stop();
        expect(listeners).toHaveLength(0);
        vi.advanceTimersByTime(60000);
        expect(tick).toHaveBeenCalledTimes(2);
        vi.useRealTimers();
    });
});
