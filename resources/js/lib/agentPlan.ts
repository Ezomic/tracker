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
    const names = step.needs.map(repositoryName);

    return names.length < 2
        ? (names[0] ?? '')
        : `${names.slice(0, -1).join(', ')} ${and} ${names[names.length - 1]}`;
}

/** The repository's name without its owner: personable/app reads as app. */
export function repositoryName(repository: string): string {
    return repository.slice(repository.lastIndexOf('/') + 1);
}
