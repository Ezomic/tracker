import { afterEach, describe, expect, it, vi } from 'vitest';
import type { AgentRunJob } from './agentProgress';
import {
    currentStep,
    minutesSince,
    requestAgentProgress,
    stepState,
} from './agentProgress';

const step = (status: string, conclusion: string | null = null) => ({
    name: 's',
    status,
    conclusion,
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('stepState', () => {
    it('reads running and waiting from the status', () => {
        expect(stepState(step('in_progress'))).toBe('running');
        expect(stepState(step('queued'))).toBe('waiting');
        expect(stepState(step('pending'))).toBe('waiting');
    });

    it('reads a finished step from its conclusion', () => {
        expect(stepState(step('completed', 'success'))).toBe('done');
        expect(stepState(step('completed', 'skipped'))).toBe('skipped');
        expect(stepState(step('completed', 'failure'))).toBe('failed');
        expect(stepState(step('completed', 'cancelled'))).toBe('failed');
    });
});

describe('currentStep', () => {
    const jobs: AgentRunJob[] = [
        {
            name: 'build',
            status: 'completed',
            conclusion: 'success',
            steps: [],
        },
        {
            name: 'publish',
            status: 'in_progress',
            conclusion: null,
            steps: [
                {
                    name: 'Download',
                    status: 'completed',
                    conclusion: 'success',
                },
                { name: 'Push', status: 'in_progress', conclusion: null },
            ],
        },
    ];

    it('names the job and step working now', () => {
        expect(currentStep(jobs)).toEqual({ job: 'publish', step: 'Push' });
    });

    it('names only the job between steps, and nothing when no job works', () => {
        expect(
            currentStep([{ ...jobs[1], steps: [jobs[1].steps[0]] }]),
        ).toEqual({ job: 'publish', step: null });
        expect(currentStep([jobs[0]])).toBeNull();
    });
});

describe('minutesSince', () => {
    it('counts whole minutes and never less than zero', () => {
        const start = '2026-12-10T12:30:00Z';

        expect(minutesSince(start, Date.parse('2026-12-10T12:42:59Z'))).toBe(
            12,
        );
        expect(minutesSince(start, Date.parse('2026-12-10T12:29:00Z'))).toBe(0);
    });
});

describe('requestAgentProgress', () => {
    it('returns the progress', async () => {
        const body = { run: null, jobs: [] };
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(new Response(JSON.stringify(body))),
        );

        expect(await requestAgentProgress('/p')).toEqual(body);
    });

    it('returns null on a failure, an odd answer or a network error', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(new Response('{}', { status: 500 })),
        );
        expect(await requestAgentProgress('/p')).toBeNull();

        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('[1]')));
        expect(await requestAgentProgress('/p')).toBeNull();

        vi.stubGlobal(
            'fetch',
            vi.fn().mockRejectedValue(new TypeError('offline')),
        );
        expect(await requestAgentProgress('/p')).toBeNull();
    });
});
