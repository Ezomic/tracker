import { describe, expect, it } from 'vitest';
import { planSteps, repositoryName } from './agentPlan';

describe('planSteps', () => {
    const plan = ['acme/app', 'acme/admin', 'acme/infra'];

    it('marks where Claude starts, what is merged and what follows', () => {
        expect(planSteps(plan, 'acme/admin')).toEqual([
            { repository: 'acme/app', state: 'done' },
            { repository: 'acme/admin', state: 'now' },
            { repository: 'acme/infra', state: 'later' },
        ]);
    });

    it('starts at the first repository of a fresh plan', () => {
        expect(planSteps(plan, 'acme/app')?.map((step) => step.state)).toEqual([
            'now',
            'later',
            'later',
        ]);
    });

    it('ends on the last repository', () => {
        expect(
            planSteps(plan, 'acme/infra')?.map((step) => step.state),
        ).toEqual(['done', 'done', 'now']);
    });

    it('shows no plan for a single repository or none', () => {
        expect(planSteps(['acme/app'], 'acme/app')).toBeNull();
        expect(planSteps([], 'acme/app')).toBeNull();
    });

    it('shows no plan when the next repository is not in it', () => {
        expect(planSteps(plan, 'acme/other')).toBeNull();
    });
});

describe('repositoryName', () => {
    it('drops the owner', () => {
        expect(repositoryName('personabledevelopment/app')).toBe('app');
    });

    it('keeps a name without an owner', () => {
        expect(repositoryName('app')).toBe('app');
    });
});
