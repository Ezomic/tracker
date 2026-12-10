import { describe, expect, it } from 'vitest';
import type { PlanStep } from './agentPlan';
import { planSteps, repositoryName, waitsOn } from './agentPlan';

const step = (
    repository: string,
    state: PlanStep['state'],
    needs: string[] = [],
): PlanStep => ({ repository, state, needs });

describe('planSteps', () => {
    it('shows a plan of two repositories or more as it is', () => {
        const steps = [
            step('acme/app', 'now'),
            step('acme/admin', 'waiting', ['acme/app']),
        ];

        expect(planSteps(steps)).toEqual(steps);
    });

    it('shows no plan for a single repository or none', () => {
        expect(planSteps([step('acme/app', 'now')])).toBeNull();
        expect(planSteps([])).toBeNull();
    });

    it('shows no plan once every repository is merged', () => {
        expect(
            planSteps([
                step('acme/app', 'merged'),
                step('acme/admin', 'merged'),
            ]),
        ).toBeNull();
    });

    it('keeps showing it while one is still open', () => {
        expect(
            planSteps([
                step('acme/app', 'merged'),
                step('acme/admin', 'built'),
            ]),
        ).not.toBeNull();
    });
});

describe('waitsOn', () => {
    it('names one repository', () => {
        expect(
            waitsOn(step('acme/admin', 'waiting', ['acme/app']), 'and'),
        ).toBe('app');
    });

    it('joins two with the word for and', () => {
        expect(
            waitsOn(
                step('acme/web', 'waiting', ['acme/app', 'acme/api']),
                'en',
            ),
        ).toBe('app en api');
    });

    it('lists more with commas before the last', () => {
        expect(
            waitsOn(
                step('acme/web', 'waiting', ['acme/a', 'acme/b', 'acme/c']),
                'and',
            ),
        ).toBe('a, b and c');
    });

    it('is empty for a step that waits on nothing', () => {
        expect(waitsOn(step('acme/app', 'now'), 'and')).toBe('');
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
