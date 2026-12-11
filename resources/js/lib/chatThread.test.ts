import { describe, expect, it } from 'vitest';
import type { ReadinessGap } from '@/types';
import {
    byPart,
    clearCount,
    gapActions,
    gapAnswer,
    partFor,
} from './chatThread';

const gap = (overrides: Partial<ReadinessGap> = {}): ReadinessGap => ({
    criterion: 'roles',
    problem: 'Who may export',
    question: 'Who may export?',
    suggestion: 'Admins only.',
    kind: 'domain',
    repository: '',
    waits_on: '',
    ...overrides,
});

describe('partFor', () => {
    it('puts technical answers in the technical part and the rest in the description', () => {
        expect(partFor('technical')).toBe('technical');
        expect(partFor('domain')).toBe('description');
        expect(partFor('')).toBe('description');
    });
});

describe('gapActions', () => {
    it('offers accept and answer for a question with a suggestion', () => {
        expect(gapActions(gap(), [], true)).toEqual({
            accept: true,
            answer: true,
            add: false,
            link: null,
        });
    });

    it('only offers answer for a question without a suggestion', () => {
        expect(gapActions(gap({ suggestion: '' }), [], true)).toMatchObject({
            accept: false,
            answer: true,
        });
    });

    it('offers add for text to add without a question', () => {
        expect(
            gapActions(gap({ question: '', suggestion: 'Text.' }), [], true),
        ).toMatchObject({ accept: false, answer: false, add: true });
    });

    it('offers to link the ticket it waits on only while it is not linked', () => {
        const waits = gap({ question: '', suggestion: 'x', waits_on: 'PB-72' });

        expect(gapActions(waits, ['PB-72'], true)).toMatchObject({
            add: false,
            link: 'PB-72',
        });
        expect(gapActions(waits, [], true).link).toBeNull();
    });

    it('offers nothing to someone who may not answer', () => {
        expect(
            gapActions(gap({ waits_on: 'PB-72' }), ['PB-72'], false),
        ).toEqual({
            accept: false,
            answer: false,
            add: false,
            link: null,
        });
    });
});

describe('gapAnswer', () => {
    it('pairs the answer with the question and the part it goes in', () => {
        expect(gapAnswer(gap({ kind: 'technical' }), ' Admins. ')).toEqual({
            question: 'Who may export?',
            answer: 'Admins.',
            part: 'technical',
        });
    });

    it('uses the problem when there is no question', () => {
        expect(gapAnswer(gap({ question: '' }), 'Text.').question).toBe(
            'Who may export',
        );
    });
});

describe('byPart', () => {
    it('groups answers per part, description first, and drops empty parts', () => {
        expect(
            byPart([
                { question: 'a', answer: '1', part: 'technical' },
                { question: 'b', answer: '2', part: 'description' },
            ]),
        ).toEqual([
            ['description', [{ question: 'b', answer: '2' }]],
            ['technical', [{ question: 'a', answer: '1' }]],
        ]);
        expect(byPart([])).toEqual([]);
    });
});

describe('clearCount', () => {
    it('counts met and not needed points as clear', () => {
        expect(
            clearCount({
                goal: 'met',
                roles: 'n/a',
                data: 'partial',
                errors: 'missing',
            }),
        ).toEqual({ clear: 2, total: 4 });
    });
});
