import { describe, expect, it } from 'vitest';
import { groupQuestions, repositoryName } from './readinessQuestions';

describe('groupQuestions', () => {
    it('groups per repository, the ticket as a whole first, technical before domain', () => {
        expect(
            groupQuestions(
                [
                    'Paging?',
                    'Who may export?',
                    'Field names?',
                    'Wording?',
                    'Split?',
                ],
                ['technical', 'domain', 'technical', 'domain', 'technical'],
                ['acme/app', '', 'acme/admin', 'acme/admin', ''],
            ),
        ).toEqual([
            { repository: '', kind: 'technical', indices: [4] },
            { repository: '', kind: 'domain', indices: [1] },
            { repository: 'acme/app', kind: 'technical', indices: [0] },
            { repository: 'acme/admin', kind: 'technical', indices: [2] },
            { repository: 'acme/admin', kind: 'domain', indices: [3] },
        ]);
    });

    it('keeps a check from before kinds and repositories as one group', () => {
        expect(groupQuestions(['One?', 'Two?'])).toEqual([
            { repository: '', kind: '', indices: [0, 1] },
        ]);
    });

    it('treats an unknown kind as unsaid', () => {
        expect(groupQuestions(['One?'], ['unsure'], [''])).toEqual([
            { repository: '', kind: '', indices: [0] },
        ]);
    });

    it('returns nothing without questions', () => {
        expect(groupQuestions([], [], [])).toEqual([]);
    });
});

describe('repositoryName', () => {
    it('drops the owner', () => {
        expect(repositoryName('personabledevelopment/app')).toBe('app');
        expect(repositoryName('app')).toBe('app');
    });
});
