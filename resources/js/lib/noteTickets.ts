import { xsrfToken } from '@/lib/issueDraft';
import type { Issue } from '@/types';

export interface NoteTicketDraft {
    title: string;
    description: string;
    type: Issue['type'];
    priority: Issue['priority'];
    parent_id: number | null;
    epic: string | null;
    duplicate_of: string | null;
}

export type NoteTicketsResult =
    { tickets: NoteTicketDraft[] } | { error: string | null };

/**
 * Ask Claude for ticket proposals from a note. Nothing is created; an error
 * without a message means a network failure.
 */
export async function requestNoteTickets(
    url: string,
    cookie: string = document.cookie,
): Promise<NoteTicketsResult> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(cookie),
            },
        });
        const body = await response.json().catch(() => null);

        if (response.ok && Array.isArray(body?.tickets)) {
            return { tickets: body.tickets };
        }

        return {
            error: typeof body?.message === 'string' ? body.message : null,
        };
    } catch {
        return { error: null };
    }
}
