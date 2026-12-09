import { describe, expect, it } from 'vitest';
import { devStage } from './devProgress';

describe('devStage', () => {
    it.each([
        [10, 'started'],
        [39, 'started'],
        [40, 'committed'],
        [69, 'committed'],
        [70, 'pullRequest'],
        [100, 'pullRequest'],
    ] as const)('names %i%% as %s', (percent, stage) => {
        expect(devStage(percent)).toBe(stage);
    });
});
