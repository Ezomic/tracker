import { describe, expect, it } from 'vitest';
import { withDecisions } from './readinessAnswers';

const answer = { question: 'Who may export?', answer: 'Admins only.' };

describe('withDecisions', () => {
    it('adds a decisions section after the description', () => {
        expect(withDecisions('Add an export.\n', 'Decisions', [answer])).toBe(
            'Add an export.\n\n## Decisions\n\n- **Who may export?** Admins only.',
        );
    });

    it('adds to the section when the description already ends with it', () => {
        const first = withDecisions('## Goal\nExport.', 'Decisions', [answer]);

        expect(
            withDecisions(first, 'Decisions', [
                { question: 'Which format?', answer: 'PDF.' },
            ]),
        ).toBe(
            '## Goal\nExport.\n\n## Decisions\n\n- **Who may export?** Admins only.\n- **Which format?** PDF.',
        );
    });

    it('starts a new section when another one follows the old decisions', () => {
        expect(
            withDecisions('## Decisions\n\n- a\n\n## Notes\nx', 'Decisions', [
                answer,
            ]),
        ).toBe(
            '## Decisions\n\n- a\n\n## Notes\nx\n\n## Decisions\n\n- **Who may export?** Admins only.',
        );
    });

    it('never writes an answer that is already there twice', () => {
        const once = withDecisions('Export.', 'Decisions', [answer, answer]);

        expect(once).toBe(
            'Export.\n\n## Decisions\n\n- **Who may export?** Admins only.',
        );
        expect(withDecisions(once, 'Decisions', [answer])).toBe(once);
        expect(
            withDecisions(once, 'Decisions', [
                answer,
                { question: 'Which format?', answer: 'PDF.' },
            ]),
        ).toBe(`${once}\n- **Which format?** PDF.`);
    });

    it('works on an empty description', () => {
        expect(withDecisions('', 'Beslissingen', [answer])).toBe(
            '## Beslissingen\n\n- **Who may export?** Admins only.',
        );
    });
});
