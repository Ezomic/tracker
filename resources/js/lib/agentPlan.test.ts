import { describe, expect, it } from 'vitest';
import type { PlanStep } from './agentPlan';
import {
    listed,
    planOrder,
    planSteps,
    repositoryName,
    waitsOn,
} from './agentPlan';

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

describe('planOrder', () => {
    it('starts every repository at once without steps', () => {
        expect(planOrder(['acme/app'], [])).toEqual({
            first: ['app'],
            then: [],
        });
    });

    it('puts the ones that wait after the ones they wait on', () => {
        expect(
            planOrder(
                ['acme/app', 'acme/admin', 'acme/infra'],
                [
                    step('acme/app', 'now'),
                    step('acme/admin', 'waiting', ['acme/app']),
                    step('acme/infra', 'now'),
                ],
            ),
        ).toEqual({
            first: ['app', 'infra'],
            then: [{ repository: 'admin', after: ['app'] }],
        });
    });
});

describe('listed', () => {
    it('joins names into one phrase', () => {
        expect(listed([], 'and')).toBe('');
        expect(listed(['a'], 'and')).toBe('a');
        expect(listed(['a', 'b'], 'and')).toBe('a and b');
        expect(listed(['a', 'b', 'c'], 'and')).toBe('a, b and c');
    });
});
