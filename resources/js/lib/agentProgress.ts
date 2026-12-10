export interface AgentRunStep {
    name: string;
    status: string;
    conclusion: string | null;
}

export interface AgentRunJob extends AgentRunStep {
    steps: AgentRunStep[];
}

export interface ActiveAgentRun {
    url: string;
    repository: string;
    startedAt: string;
}

export interface AgentProgress {
    /** Null once no run builds the ticket any more. */
    run: ActiveAgentRun | null;
    /** Null when GitHub could not be read just now. */
    jobs: AgentRunJob[] | null;
}

export type StepState = 'done' | 'running' | 'failed' | 'skipped' | 'waiting';

/** GitHub's status and conclusion folded into what the tab shows. */
export function stepState(step: AgentRunStep): StepState {
    if (step.status === 'in_progress') {
        return 'running';
    }

    if (step.status !== 'completed') {
        return 'waiting';
    }

    switch (step.conclusion) {
        case 'success':
            return 'done';
        case 'skipped':
            return 'skipped';
        default:
            return 'failed';
    }
}

/** The job and step working now, to name in one line. */
export function currentStep(
    jobs: AgentRunJob[],
): { job: string; step: string | null } | null {
    const job = jobs.find((candidate) => candidate.status === 'in_progress');

    if (job === undefined) {
        return null;
    }

    const step = job.steps.find(
        (candidate) => candidate.status === 'in_progress',
    );

    return { job: job.name, step: step?.name ?? null };
}

/** Whole minutes since the run started, at least 0. */
export function minutesSince(iso: string, now: number = Date.now()): number {
    return Math.max(0, Math.floor((now - new Date(iso).getTime()) / 60000));
}

/** The run's progress, or null on a network or server failure (the tab tries again). */
export async function requestAgentProgress(
    url: string,
): Promise<AgentProgress | null> {
    try {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            return null;
        }

        const body = await response.json();

        return typeof body === 'object' && body !== null && 'run' in body
            ? (body as AgentProgress)
            : null;
    } catch {
        return null;
    }
}
