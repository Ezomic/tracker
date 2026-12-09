import { computed, ref } from 'vue';
import { xsrfToken } from '@/lib/issueDraft';

export type ReadinessGain = { before: number; after: number };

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
    clean: boolean = false,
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
            body: JSON.stringify(
                clean ? { repository, clean } : { repository },
            ),
        });
        const body = await response.json().catch(() => null);

        if (response.ok && typeof body?.context === 'string') {
            return {
                context: body.context,
                gain:
                    typeof body.score_before === 'number' &&
                    typeof body.score_after === 'number'
                        ? { before: body.score_before, after: body.score_after }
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

export type Blocker = {
    identifier: string;
    title: string;
    status: string;
};

/**
 * The tickets this one is blocked by that are not done yet: Claude would
 * build on work that is not there.
 */
export function openBlockers(
    links: { relation: string; issue: Blocker }[],
): Blocker[] {
    return links
        .filter(
            (link) =>
                link.relation === 'blocked_by' && link.issue.status !== 'done',
        )
        .map((link) => link.issue);
}

/**
 * How the dialog words a readiness gain: a rise names both scores, no rise
 * says the score stays.
 */
export function gainMessage(gain: ReadinessGain): {
    key: 'agent.readinessGain' | 'agent.readinessSame';
    params: Record<string, number>;
} {
    return gain.after > gain.before
        ? {
              key: 'agent.readinessGain',
              params: {
                  before: gain.before,
                  after: gain.after,
                  added: gain.after - gain.before,
              },
          }
        : { key: 'agent.readinessSame', params: { score: gain.before } };
}

/**
 * The start dialog's context box and its AI draft. A draft only ever fills a
 * box the person has not edited, a newer request or a start makes an older
 * answer count for nothing, and a box that already holds the draft for this
 * repository and kind of run (clean or not) is not asked for again.
 */
export function createContextDraft(
    request: (
        repository: string,
        clean: boolean,
    ) => Promise<AgentContextResult>,
) {
    const text = ref('');
    const drafting = ref(false);
    const failed = ref(false);
    const message = ref<string | null>(null);
    /** The readiness score now and with the draft, while the box holds a draft. */
    const gain = ref<ReadinessGain | null>(null);
    const lastDraft = ref('');
    /** Whether the person changed the box since the last draft filled it. */
    const edited = computed(() => text.value !== lastDraft.value);
    let draftedFor: string | null = null;
    let generation = 0;

    async function draft(
        repository: string,
        clean: boolean = false,
    ): Promise<void> {
        const key = `${repository}|${clean}`;

        if (edited.value || (draftedFor === key && !failed.value)) {
            return;
        }

        const current = ++generation;
        // Another repository's draft says what to do there, not here.
        text.value = lastDraft.value = '';
        draftedFor = null;
        gain.value = null;
        drafting.value = true;
        failed.value = false;
        message.value = null;

        const result = await request(repository, clean);

        if (current !== generation) {
            return;
        }

        drafting.value = false;

        if (edited.value) {
            return;
        }

        if ('context' in result) {
            text.value = lastDraft.value = result.context;
            draftedFor = key;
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
        text.value = lastDraft.value = '';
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
