export type DevStage = 'started' | 'committed' | 'pullRequest';

/**
 * The step behind an In Progress card's percentage, matching the server's
 * App\Support\DevProgress: 10 started, 40 committed, 70 pull request.
 */
export function devStage(percent: number): DevStage {
    if (percent >= 70) {
        return 'pullRequest';
    }

    return percent >= 40 ? 'committed' : 'started';
}
