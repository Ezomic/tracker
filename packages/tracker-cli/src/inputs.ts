import { UsageError } from './errors.js';

export const STATUSES = [
    'backlog',
    'in_progress',
    'in_review',
    'done',
] as const;
export const PRIORITIES = ['none', 'low', 'medium', 'high', 'urgent'] as const;
export const TYPES = ['feature', 'fix'] as const;
export const ARCHIVED_MODES = ['exclude', 'include', 'only'] as const;

export type Status = (typeof STATUSES)[number];
export type Priority = (typeof PRIORITIES)[number];
export type IssueType = (typeof TYPES)[number];
export type ArchivedMode = (typeof ARCHIVED_MODES)[number];

export const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;

// Identifiers and keys end up in URL paths. Holding them to this shape is what
// keeps a value like "bulk" or "../projects/X" from reaching another endpoint.
const IDENTIFIER = /^[A-Z][A-Z0-9]*-[1-9][0-9]*$/;
const PROJECT_KEY = /^[A-Z][A-Z0-9]*$/;

export function identifier(value: string): string {
    const normalised = value.trim().toUpperCase();

    if (!IDENTIFIER.test(normalised)) {
        throw new UsageError(
            `"${value}" is not an issue identifier like TRACK-123.`,
        );
    }

    return normalised;
}

export function projectKey(value: string): string {
    const normalised = value.trim().toUpperCase();

    if (!PROJECT_KEY.test(normalised)) {
        throw new UsageError(`"${value}" is not a project key like TRACK.`);
    }

    return normalised;
}

export function requiredText(value: string, field: string): string {
    const trimmed = value.trim();

    if (trimmed === '') {
        throw new UsageError(`The ${field} cannot be empty.`);
    }

    return trimmed;
}

/** Trimmed, empties dropped, duplicates (ignoring case) collapsed onto the first spelling. */
export function labelNames(values: readonly string[]): string[] {
    const seen = new Set<string>();
    const names: string[] = [];

    for (const value of values) {
        const name = value.trim();
        const key = name.toLowerCase();

        if (name !== '' && !seen.has(key)) {
            seen.add(key);
            names.push(name);
        }
    }

    return names;
}

export function splitList(value: string): string[] {
    return value.split(',');
}

export function choice<T extends string>(
    value: string,
    allowed: readonly T[],
    field: string,
): T {
    const normalised = value.trim().toLowerCase();
    const match = allowed.find((option) => option === normalised);

    if (match === undefined) {
        throw new UsageError(
            `The ${field} must be one of: ${allowed.join(', ')}.`,
        );
    }

    return match;
}

export function positiveInteger(value: string, field: string): number {
    if (!/^[0-9]+$/.test(value.trim()) || Number(value) < 1) {
        throw new UsageError(
            `The ${field} must be a whole number of 1 or more.`,
        );
    }

    return Number(value);
}

/** Absent stays absent; blank means "clear it". */
export function clearable(
    value: string | null | undefined,
): string | null | undefined {
    if (value === undefined || value === null) {
        return value;
    }

    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

export function optionalText(value: string | undefined): string | undefined {
    const trimmed = value?.trim();

    return trimmed === '' ? undefined : trimmed;
}
