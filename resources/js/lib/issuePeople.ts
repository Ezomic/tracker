import type { IssueUser } from '@/types';

/** The assignee picker's value: a member's id, or one of these two. */
export const UNASSIGNED = 'unassigned';
export const BY_NAME = 'name';

export type AssigneeFields = { assignee_id: string; assignee_name: string };

/** The person shown for an assignee or reporter; `external` has no account here. */
export type Person = { name: string; external: boolean };

/**
 * What the forms send for the assignee. A member or a typed-in name, never
 * both, and a blank name is no one rather than an empty string assignee.
 */
export function assigneeFields(choice: string, name: string): AssigneeFields {
    if (choice === BY_NAME) {
        return { assignee_id: '', assignee_name: name.trim() };
    }

    if (choice === UNASSIGNED || choice === '') {
        return { assignee_id: '', assignee_name: '' };
    }

    return { assignee_id: choice, assignee_name: '' };
}

/** "Someone else" is picked but no name is typed yet. */
export function pendingName(choice: string, name: string): boolean {
    return choice === BY_NAME && name.trim() === '';
}

/** The picker's starting value for an issue. */
export function assigneeChoice(issue: {
    assignee: IssueUser | null;
    assigneeName?: string | null;
}): string {
    if (issue.assignee) {
        return String(issue.assignee.id);
    }

    return issue.assigneeName ? BY_NAME : UNASSIGNED;
}

/** Who works on the issue: the member, else the typed-in name. */
export function assigneePerson(issue: {
    assignee: IssueUser | null;
    assigneeName?: string | null;
}): Person | null {
    if (issue.assignee) {
        return { name: issue.assignee.name, external: false };
    }

    return issue.assigneeName
        ? { name: issue.assigneeName, external: true }
        : null;
}

/**
 * What the reporter field sends. It starts out showing the member who filed
 * the issue; leaving that name (or clearing the field) stores no separate
 * name, so the issue keeps pointing at that member.
 */
export function reporterField(
    typed: string,
    filedBy: string | null | undefined,
): string {
    const name = typed.trim();

    return name === '' || name === (filedBy ?? '').trim() ? '' : name;
}
