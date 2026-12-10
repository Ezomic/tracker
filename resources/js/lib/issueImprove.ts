import { xsrfToken } from '@/lib/issueDraft';

export type ImproveResult = { description: string } | { error: string | null };

/**
 * Ask Claude for a better description, or for one with accepted answers worked
 * in (with a body). Nothing is saved; the caller decides. An error without a
 * message means a network failure.
 */
export async function requestImprovement(
    url: string,
    body: Record<string, unknown> | null = null,
    cookie: string = document.cookie,
): Promise<ImproveResult> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(body === null
                    ? {}
                    : { 'Content-Type': 'application/json' }),
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(cookie),
            },
            ...(body === null ? {} : { body: JSON.stringify(body) }),
        });
        const answer = await response.json().catch(() => null);

        if (response.ok && typeof answer?.description === 'string') {
            return { description: answer.description };
        }

        return {
            error: typeof answer?.message === 'string' ? answer.message : null,
        };
    } catch {
        return { error: null };
    }
}

/**
 * Keep the current description as a version before the page replaces it.
 * A failure is ignored: the replacement itself is also kept by the server.
 */
export async function keepDescription(
    url: string,
    reason: 'before_improve' | 'before_restore' | 'before_answers',
    cookie: string = document.cookie,
): Promise<void> {
    try {
        await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(cookie),
            },
            body: JSON.stringify({ reason }),
        });
    } catch {
        // The save that follows still records a version of its own.
    }
}
