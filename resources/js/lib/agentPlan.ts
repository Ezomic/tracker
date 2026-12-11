export type PlanStepState = 'merged' | 'built' | 'building' | 'now' | 'waiting';

export interface PlanStep {
    repository: string;
    state: PlanStepState;
    /** The repositories it waits on until they are built. */
    needs: string[];
}

/**
 * The plan's steps worth showing: a plan of two repositories or more, and not
 * once every one of them is merged (the ticket is built).
 */
export function planSteps(steps: PlanStep[]): PlanStep[] | null {
    if (steps.length < 2 || steps.every((step) => step.state === 'merged')) {
        return null;
    }

    return steps;
}

/** The repositories a step waits on, by name, for one sentence: "app and api". */
export function waitsOn(step: PlanStep, and: string): string {
    return listed(step.needs.map(repositoryName), and);
}

/** The repository's name without its owner: personable/app reads as app. */
export function repositoryName(repository: string): string {
    return repository.slice(repository.lastIndexOf('/') + 1);
}

/** The order a ticket is built in, for one sentence on the AI tab. */
export interface PlanOrder {
    /** The repositories that start right away. */
    first: string[];
    /** Each one that waits, with the ones it waits on, all by name. */
    then: { repository: string; after: string[] }[];
}

/**
 * The order of the repositories a ticket is built in, by name. Without steps
 * (a plan of one, or a check that named no needs) every repository starts
 * right away.
 */
export function planOrder(
    repositories: string[],
    steps: PlanStep[],
): PlanOrder {
    if (steps.length === 0) {
        return { first: repositories.map(repositoryName), then: [] };
    }

    return {
        first: steps
            .filter((step) => step.needs.length === 0)
            .map((step) => repositoryName(step.repository)),
        then: steps
            .filter((step) => step.needs.length > 0)
            .map((step) => ({
                repository: repositoryName(step.repository),
                after: step.needs.map(repositoryName),
            })),
    };
}

/** Names as one phrase: "app", "app and api", "app, api and admin". */
export function listed(names: string[], and: string): string {
    return names.length < 2
        ? (names[0] ?? '')
        : `${names.slice(0, -1).join(', ')} ${and} ${names[names.length - 1]}`;
}
