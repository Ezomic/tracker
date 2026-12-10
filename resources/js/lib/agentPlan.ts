export type PlanStepState = 'done' | 'now' | 'later';

export interface PlanStep {
    repository: string;
    state: PlanStepState;
}

/**
 * The readiness check's repository plan as steps around where Claude starts
 * next: the ones before it are merged, the ones after it start by themselves
 * once the pull request before them is merged. Null when there is no plan
 * worth showing (one repository or none), or when the next repository is not
 * part of it (the plan is finished, or the project's repositories changed).
 */
export function planSteps(plan: string[], next: string): PlanStep[] | null {
    const at = plan.indexOf(next);

    if (plan.length < 2 || at === -1) {
        return null;
    }

    return plan.map((repository, index) => ({
        repository,
        state: index < at ? 'done' : index === at ? 'now' : 'later',
    }));
}

/** The repository's name without its owner: personable/app reads as app. */
export function repositoryName(repository: string): string {
    return repository.slice(repository.lastIndexOf('/') + 1);
}
