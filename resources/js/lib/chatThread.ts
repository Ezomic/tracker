import type { ReadinessAnswer } from '@/lib/readinessAnswers';
import type { ReadinessGap } from '@/types';

/** Which part of the ticket an answer goes in: how to build it, or what and why. */
export type TicketPart = 'description' | 'technical';

/** A gap's answer, with the part of the ticket it belongs in. */
export interface GapAnswer extends ReadinessAnswer {
    part: TicketPart;
}

/** Technical answers go in the technical part, the rest in the description. */
export function partFor(kind: string): TicketPart {
    return kind === 'technical' ? 'technical' : 'description';
}

/**
 * What a person can do with one gap in the chat: accept the suggested
 * answer, answer it themselves, add the suggested text when there is no
 * question, or link the ticket it waits on when that is not linked yet.
 */
export interface GapActions {
    accept: boolean;
    answer: boolean;
    add: boolean;
    link: string | null;
}

export function gapActions(
    gap: ReadinessGap,
    unlinked: string[],
    canAnswer: boolean,
): GapActions {
    const asked = gap.question !== '';

    return {
        accept: canAnswer && asked && gap.suggestion !== '',
        answer: canAnswer && asked,
        add:
            canAnswer && !asked && gap.suggestion !== '' && gap.waits_on === '',
        link:
            canAnswer && gap.waits_on !== '' && unlinked.includes(gap.waits_on)
                ? gap.waits_on
                : null,
    };
}

/** The gap as an answer to work into the ticket: its question, or else its problem. */
export function gapAnswer(gap: ReadinessGap, answer: string): GapAnswer {
    return {
        question: gap.question !== '' ? gap.question : gap.problem,
        answer: answer.trim(),
        part: partFor(gap.kind),
    };
}

/** The answers split per part of the ticket, leaving out parts without any. */
export function byPart(
    answers: GapAnswer[],
): [TicketPart, ReadinessAnswer[]][] {
    return (['description', 'technical'] as const)
        .map((part): [TicketPart, ReadinessAnswer[]] => [
            part,
            answers
                .filter((answer) => answer.part === part)
                .map(({ question, answer }) => ({ question, answer })),
        ])
        .filter(([, list]) => list.length > 0);
}

/** "7 of 8 clear": the checklist points met or not needed, of all of them. */
export function clearCount(criteria: Record<string, string>): {
    clear: number;
    total: number;
} {
    const ratings = Object.values(criteria);

    return {
        clear: ratings.filter((rating) => rating === 'met' || rating === 'n/a')
            .length,
        total: ratings.length,
    };
}
