import { describe, expect, it } from 'vitest';
import {
    assigneeChoice,
    assigneeFields,
    assigneePerson,
    BY_NAME,
    pendingName,
    reporterField,
    UNASSIGNED,
} from './issuePeople';

const ada = { id: 7, name: 'Ada Lovelace', email: 'ada@example.com' };

describe('assigneeFields', () => {
    it('sends a member and no name', () => {
        expect(assigneeFields('7', 'Client Bob')).toEqual({
            assignee_id: '7',
            assignee_name: '',
        });
    });

    it('sends a trimmed name and no member', () => {
        expect(assigneeFields(BY_NAME, '  Client Bob ')).toEqual({
            assignee_id: '',
            assignee_name: 'Client Bob',
        });
    });

    it('sends neither when unassigned', () => {
        const empty = { assignee_id: '', assignee_name: '' };

        expect(assigneeFields(UNASSIGNED, 'Client Bob')).toEqual(empty);
        expect(assigneeFields('', 'Client Bob')).toEqual(empty);
    });
});

describe('assigneeChoice', () => {
    it('picks the member first', () => {
        expect(assigneeChoice({ assignee: ada, assigneeName: null })).toBe('7');
    });

    it('picks the name option for a typed-in assignee', () => {
        expect(assigneeChoice({ assignee: null, assigneeName: 'Bob' })).toBe(
            BY_NAME,
        );
    });

    it('is unassigned with neither', () => {
        expect(assigneeChoice({ assignee: null, assigneeName: null })).toBe(
            UNASSIGNED,
        );
        expect(assigneeChoice({ assignee: null })).toBe(UNASSIGNED);
    });
});

describe('assigneePerson', () => {
    it('shows the member', () => {
        expect(assigneePerson({ assignee: ada, assigneeName: null })).toEqual({
            name: 'Ada Lovelace',
            external: false,
        });
    });

    it('shows the typed-in name as someone without an account', () => {
        expect(assigneePerson({ assignee: null, assigneeName: 'Bob' })).toEqual(
            { name: 'Bob', external: true },
        );
    });

    it('shows no one with neither', () => {
        expect(assigneePerson({ assignee: null, assigneeName: '' })).toBeNull();
        expect(assigneePerson({ assignee: null })).toBeNull();
    });
});

describe('reporterField', () => {
    it('keeps a name that differs from whoever filed it', () => {
        expect(reporterField('  Client Bob ', 'Ada Lovelace')).toBe(
            'Client Bob',
        );
    });

    it('stores nothing when the field still names whoever filed it', () => {
        expect(reporterField('Ada Lovelace ', ' Ada Lovelace')).toBe('');
    });

    it('stores nothing when cleared', () => {
        expect(reporterField('   ', 'Ada Lovelace')).toBe('');
    });

    it('keeps the name when nobody filed it', () => {
        expect(reporterField('Client Bob', null)).toBe('Client Bob');
        expect(reporterField('Client Bob', undefined)).toBe('Client Bob');
    });
});

describe('pendingName', () => {
    it('is pending while the name option has no name', () => {
        expect(pendingName(BY_NAME, '  ')).toBe(true);
    });

    it('is not pending once a name is typed or another option is picked', () => {
        expect(pendingName(BY_NAME, 'Bob')).toBe(false);
        expect(pendingName(UNASSIGNED, '')).toBe(false);
        expect(pendingName('7', '')).toBe(false);
    });
});
