import { ref, watch } from 'vue';
import { xsrfToken } from '@/lib/issueDraft';

export type ReadinessGain = { before: number | null; after: number };

export type AgentContextResult =
    { context: string; gain: ReadinessGain | null } | { error: string | null };

/**
 * Ask the AI for extra context for a run in the repository. Nothing is saved;
 * the dialog prefills it for the person to edit. An error without a message
 * means a network failure.
 */
export async function requestAgentContext(
    url: string,
    repository: string,
    cookie: string = document.cookie,
): Promise<AgentContextResult> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(cookie),
            },
            body: JSON.stringify({ repository }),
        });
        const body = await response.json().catch(() => null);

        if (response.ok && typeof body?.context === 'string') {
            return {
                context: body.context,
                gain:
                    typeof body.score_after === 'number'
                        ? {
                              before:
                                  typeof body.score_before === 'number'
                                      ? body.score_before
                                      : null,
                              after: body.score_after,
                          }
                        : null,
            };
        }

        // Only our own failure carries a message meant for people; a throttle's is not translated.
        return {
            error:
                response.status === 502 && typeof body?.message === 'string'
                    ? body.message
                    : null,
        };
    } catch {
        return { error: null };
    }
}

/**
 * The start dialog's context box and its AI draft. A draft only ever fills a
 * box the person has not edited, a newer request or a start makes an older
 * answer count for nothing, and a box that already holds this repository's
 * draft is not asked for again.
 */
export function createContextDraft(
    request: (repository: string) => Promise<AgentContextResult>,
) {
    const text = ref('');
    const drafting = ref(false);
    const failed = ref(false);
    const message = ref<string | null>(null);
    /** The readiness score now and with the draft, while the box holds a draft. */
    const gain = ref<ReadinessGain | null>(null);
    const edited = ref(false);
    let lastDraft = '';
    let draftedFor: string | null = null;
    let generation = 0;

    const isEdited = (): boolean => text.value !== lastDraft;

    watch(text, () => {
        edited.value = isEdited();
    });

    async function draft(repository: string): Promise<void> {
        if (isEdited() || (draftedFor === repository && !failed.value)) {
            return;
        }

        const current = ++generation;
        // Another repository's draft says what to do there, not here.
        text.value = lastDraft = '';
        draftedFor = null;
        gain.value = null;
        drafting.value = true;
        failed.value = false;
        message.value = null;

        const result = await request(repository);

        if (current !== generation) {
            return;
        }

        drafting.value = false;

        if (isEdited()) {
            return;
        }

        if ('context' in result) {
            text.value = lastDraft = result.context;
            draftedFor = repository;
            gain.value = result.gain;

            return;
        }

        failed.value = true;
        message.value = result.error;
    }

    /** Whatever is still being drafted is no longer wanted. */
    function stop(): void {
        generation++;
        drafting.value = false;
    }

    /** After a start: an empty box, and the next open drafts afresh. */
    function clear(): void {
        stop();
        text.value = lastDraft = '';
        draftedFor = null;
        gain.value = null;
        failed.value = false;
        message.value = null;
    }

    return {
        text,
        drafting,
        failed,
        message,
        gain,
        edited,
        draft,
        stop,
        clear,
    };
}
