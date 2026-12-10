import { describe, expect, it } from 'vitest';
import type { AgentRunSummary } from './agentRuns';
import { agentRunRepository, agentRunState } from './agentRuns';

const run: AgentRunSummary = {
    url: 'https://github.com/acme/admin/actions/runs/2',
    repository: 'acme/admin',
    startedAt: '2026-12-10T11:47:00+00:00',
    state: 'running',
    finishedAt: null,
};

describe('agentRunState', () => {
    it('keeps running and success', () => {
        expect(agentRunState('running')).toBe('running');
        expect(agentRunState('success')).toBe('success');
    });

    it('folds the failing conclusions into failure', () => {
        expect(agentRunState('failure')).toBe('failure');
        expect(agentRunState('timed_out')).toBe('failure');
        expect(agentRunState('startup_failure')).toBe('failure');
    });

    it('shows a cancelled run as stopped and anything else as ended', () => {
        expect(agentRunState('cancelled')).toBe('stopped');
        expect(agentRunState('skipped')).toBe('ended');
        expect(agentRunState('finished')).toBe('ended');
    });

    it('has no state for a run it cannot follow', () => {
        expect(agentRunState(null)).toBeNull();
    });
});

describe('agentRunRepository', () => {
    it('names the repository without its owner', () => {
        expect(agentRunRepository(run)).toBe('admin');
    });

    it('is empty when the repository is unknown', () => {
        expect(agentRunRepository({ ...run, repository: null })).toBe('');
    });
});
