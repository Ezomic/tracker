<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Check, Link2, Send, Sparkles } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import AutoTextarea from '@/components/AutoTextarea.vue';
import ChatEntry from '@/components/ChatEntry.vue';
import ReadinessQuestions from '@/components/ReadinessQuestions.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { GapAnswer } from '@/lib/chatThread';
import { gapActions, gapAnswer } from '@/lib/chatThread';
import type { ReadinessAnswer } from '@/lib/readinessAnswers';
import {
    store as storeMessage,
    undo as undoMessage,
} from '@/routes/issues/chat';
import { store as storeLink } from '@/routes/issues/links';
import { approve as approvePullRequest } from '@/routes/issues/pull-requests';
import type { ChatItem, IssueReadiness, ReadinessGap } from '@/types';

const props = defineProps<{
    identifier: string;
    items: ChatItem[];
    readiness: IssueReadiness | null;
    /** May edit the ticket, so may chat, answer and link. */
    canChat: boolean;
    /** Claude is building the ticket: answers wait until it is done. */
    locked?: boolean;
    /** Claude is working accepted answers into the ticket. */
    answering?: boolean;
    answerError?: string | null;
    /** The ticket has a description but no technical part yet. */
    canSplit?: boolean;
}>();

const emit = defineEmits<{
    answered: [answers: GapAnswer[]];
    answeredOld: [answers: ReadinessAnswer[]];
}>();

const page = usePage();
const error = computed(
    () => page.props.errors?.chat ?? page.props.errors?.message ?? null,
);

const draft = ref('');
const pending = ref<string | null>(null);
const busy = ref<string | null>(null);
const list = ref<HTMLElement | null>(null);

// Gaps taken (answered, added or linked) until the next check replaces them.
const taken = ref<number[]>([]);
const answeringIndex = ref<number | null>(null);
const ownAnswer = ref('');

watch(
    () => props.readiness,
    () => {
        taken.value = [];
        answeringIndex.value = null;
    },
);

const unlinked = computed(
    () =>
        props.readiness?.blockerSuggestions?.map(
            (suggestion) => suggestion.identifier,
        ) ?? [],
);

// The check sits in the thread at the time it ran: what came before it, then
// its gaps, then what was said since.
const split = computed(() => {
    const at = props.readiness?.checkedAt ?? null;

    return {
        before: props.items.filter(
            (item) => at === null || item.createdAt <= at,
        ),
        after:
            at === null
                ? []
                : props.items.filter((item) => item.createdAt > at),
    };
});

// The pull request's card shows under the first message about it only.
const pullRequestCards = computed(() => {
    const seen = new Set<number>();
    const first = new Set<string>();

    for (const item of props.items) {
        if (
            item.kind === 'message' &&
            item.pullRequest &&
            !seen.has(item.pullRequest.id)
        ) {
            seen.add(item.pullRequest.id);
            first.add(item.id);
        }
    }

    return first;
});

function approve(pullRequestId: number): void {
    busy.value = `approve-${pullRequestId}`;
    router.post(
        approvePullRequest({
            issue: props.identifier,
            pullRequest: pullRequestId,
        }).url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

const gaps = computed<ReadinessGap[] | null>(
    () => props.readiness?.gaps ?? null,
);

function actions(gap: ReadinessGap) {
    return gapActions(gap, unlinked.value, props.canChat && !props.locked);
}

function take(index: number, answer: string): void {
    const gap = gaps.value?.[index];

    if (gap === undefined || props.answering || answer.trim() === '') {
        return;
    }

    taken.value = [...taken.value, index];
    answeringIndex.value = null;
    emit('answered', [gapAnswer(gap, answer)]);
}

function link(index: number, blocker: string): void {
    busy.value = `link-${index}`;
    router.post(
        storeLink({ issue: props.identifier }).url,
        { relation: 'blocked_by', issue: blocker },
        {
            preserveScroll: true,
            onSuccess: () => {
                taken.value = [...taken.value, index];
            },
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

function scrollDown(): void {
    void nextTick(() => {
        list.value?.scrollTo({ top: list.value.scrollHeight });
    });
}

watch(() => props.items.length, scrollDown);

function send(text: string = draft.value): void {
    const message = text.trim();

    if (message === '' || pending.value !== null) {
        return;
    }

    pending.value = message;
    draft.value = '';
    scrollDown();
    router.post(
        storeMessage({ issue: props.identifier }).url,
        { message },
        {
            preserveScroll: true,
            preserveState: true,
            onError: () => {
                draft.value = message;
            },
            onFinish: () => {
                pending.value = null;
            },
        },
    );
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        send();
    }
}

function undo(messageId: number): void {
    busy.value = `undo-${messageId}`;
    router.post(
        undoMessage({ issue: props.identifier, message: messageId }).url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

function time(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}
</script>

<template>
    <section
        class="flex min-h-[28rem] flex-col rounded-lg border border-border"
        data-test="chat-thread"
    >
        <div
            ref="list"
            class="flex max-h-[70vh] flex-1 flex-col gap-3 overflow-y-auto p-3"
        >
            <ChatEntry
                v-for="item in split.before"
                :key="item.id"
                :item="item"
                :can-undo="canChat && !locked"
                :busy="busy !== null"
                :undoing="
                    item.kind === 'message' && busy === `undo-${item.messageId}`
                "
                :show-pull-request="pullRequestCards.has(item.id)"
                :can-approve="canChat"
                :approving="
                    item.kind === 'message' &&
                    item.pullRequest !== null &&
                    busy === `approve-${item.pullRequest.id}`
                "
                @undo="undo"
                @approve="approve"
            />
            <template v-if="readiness">
                <p
                    class="flex items-center gap-2 text-xs text-muted-foreground before:h-px before:flex-1 before:bg-border after:h-px after:flex-1 after:bg-border"
                >
                    {{
                        $t('chat.checked', { date: time(readiness.checkedAt) })
                    }}
                </p>

                <div
                    v-if="gaps !== null && gaps.length === 0"
                    class="flex gap-2"
                >
                    <span
                        class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-sky-500/10 text-sky-700 dark:text-sky-300"
                    >
                        <Sparkles class="size-3.5" />
                    </span>
                    <p class="text-sm">{{ $t('chat.noGaps') }}</p>
                </div>

                <div
                    v-for="(gap, index) in gaps ?? []"
                    :key="`gap-${index}`"
                    class="flex max-w-[92%] gap-2"
                    data-test="chat-gap"
                >
                    <span
                        class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-sky-500/10 text-sky-700 dark:text-sky-300"
                    >
                        <Sparkles class="size-3.5" />
                    </span>
                    <div class="grid min-w-0 gap-1 text-sm">
                        <p class="text-xs text-muted-foreground">
                            {{ $t(`readiness.criteria.${gap.criterion}`) }}
                            <template v-if="gap.kind">
                                · {{ $t(`chat.kinds.${gap.kind}`) }}
                            </template>
                            <template v-if="gap.repository">
                                · {{ gap.repository }}
                            </template>
                        </p>
                        <p>{{ gap.problem }}</p>
                        <p v-if="gap.question" class="font-medium">
                            {{ gap.question }}
                        </p>
                        <p v-if="gap.suggestion" class="text-muted-foreground">
                            <span class="font-medium text-foreground">
                                {{
                                    gap.question
                                        ? $t('chat.suggested')
                                        : $t('chat.toAdd')
                                }}
                            </span>
                            {{ gap.suggestion }}
                        </p>

                        <p
                            v-if="taken.includes(index)"
                            class="flex items-center gap-1 text-xs text-emerald-600 dark:text-emerald-400"
                        >
                            <Check class="size-3" />
                            {{
                                actions(gap).link
                                    ? $t('chat.linked')
                                    : $t('chat.added')
                            }}
                        </p>
                        <div
                            v-else-if="answeringIndex === index"
                            class="grid gap-1.5"
                        >
                            <AutoTextarea
                                v-model="ownAnswer"
                                rows="2"
                                :placeholder="$t('chat.ownAnswer')"
                                class="w-full rounded-md border border-input bg-transparent px-2 py-1.5 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                            <div class="flex gap-1.5">
                                <Button
                                    size="sm"
                                    :disabled="
                                        answering === null ||
                                        ownAnswer.trim() === '' ||
                                        props.answering
                                    "
                                    @click="take(index, ownAnswer)"
                                >
                                    {{ $t('chat.addAnswer') }}
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    @click="answeringIndex = null"
                                >
                                    {{ $t('common.cancel') }}
                                </Button>
                            </div>
                        </div>
                        <div
                            v-else-if="
                                actions(gap).accept ||
                                actions(gap).answer ||
                                actions(gap).add ||
                                actions(gap).link
                            "
                            class="flex flex-wrap gap-1.5"
                        >
                            <Button
                                v-if="actions(gap).link"
                                size="sm"
                                variant="outline"
                                class="h-7 text-xs"
                                :disabled="busy !== null"
                                @click="link(index, actions(gap).link!)"
                            >
                                <Spinner v-if="busy === `link-${index}`" />
                                <Link2 v-else class="size-3" />
                                {{
                                    $t('chat.linkBlocker', {
                                        issue: actions(gap).link,
                                    })
                                }}
                            </Button>
                            <Button
                                v-if="actions(gap).accept"
                                size="sm"
                                variant="outline"
                                class="h-7 text-xs"
                                :disabled="props.answering"
                                @click="take(index, gap.suggestion)"
                            >
                                <Check class="size-3" />
                                {{ $t('chat.accept') }}
                            </Button>
                            <Button
                                v-if="actions(gap).add"
                                size="sm"
                                variant="outline"
                                class="h-7 text-xs"
                                :disabled="props.answering"
                                @click="take(index, gap.suggestion)"
                            >
                                <Check class="size-3" />
                                {{ $t('chat.addToTicket') }}
                            </Button>
                            <Button
                                v-if="actions(gap).answer"
                                size="sm"
                                variant="ghost"
                                class="h-7 text-xs"
                                :disabled="props.answering"
                                @click="
                                    answeringIndex = index;
                                    ownAnswer = '';
                                "
                            >
                                {{ $t('chat.answerYourself') }}
                            </Button>
                        </div>
                    </div>
                </div>

                <div v-if="gaps === null" class="grid gap-2 text-sm">
                    <ul
                        v-if="readiness.missing.length > 0"
                        class="list-disc space-y-0.5 pl-5"
                    >
                        <li v-for="item in readiness.missing" :key="item">
                            {{ item }}
                        </li>
                    </ul>
                    <ReadinessQuestions
                        v-if="readiness.questions.length > 0"
                        :questions="readiness.questions"
                        :suggestions="readiness.suggestions"
                        :kinds="readiness.questionKinds"
                        :repositories="readiness.questionRepositories"
                        :can-answer="canChat"
                        :answering="props.answering || locked"
                        @answer="(answers) => emit('answeredOld', answers)"
                    />
                </div>
            </template>

            <ChatEntry
                v-for="item in split.after"
                :key="item.id"
                :item="item"
                :can-undo="canChat && !locked"
                :busy="busy !== null"
                :undoing="
                    item.kind === 'message' && busy === `undo-${item.messageId}`
                "
                :show-pull-request="pullRequestCards.has(item.id)"
                :can-approve="canChat"
                :approving="
                    item.kind === 'message' &&
                    item.pullRequest !== null &&
                    busy === `approve-${item.pullRequest.id}`
                "
                @undo="undo"
                @approve="approve"
            />
            <div v-if="pending !== null" class="grid gap-3">
                <p
                    class="ml-auto max-w-[85%] rounded-lg bg-muted px-3 py-2 text-sm whitespace-pre-wrap"
                >
                    {{ pending }}
                </p>
                <p
                    class="flex items-center gap-2 text-xs text-muted-foreground"
                >
                    <Spinner />
                    {{ $t('chat.thinking') }}
                </p>
            </div>
            <p
                v-if="props.answering"
                class="flex items-center gap-2 text-xs text-muted-foreground"
            >
                <Spinner />
                {{ $t('chat.working') }}
            </p>
        </div>

        <div v-if="canChat" class="grid gap-2 border-t border-border p-3">
            <p v-if="answerError" class="text-xs text-destructive" role="alert">
                {{ answerError }}
            </p>
            <p v-if="error" class="text-xs text-destructive" role="alert">
                {{ error }}
            </p>
            <Button
                v-if="canSplit && !locked"
                size="sm"
                variant="ghost"
                class="h-7 justify-self-start text-xs"
                :disabled="pending !== null"
                @click="send($t('chat.splitMessage'))"
            >
                <Sparkles class="size-3" />
                {{ $t('chat.split') }}
            </Button>
            <div class="flex items-end gap-2">
                <AutoTextarea
                    v-model="draft"
                    rows="1"
                    name="message"
                    :placeholder="$t('chat.placeholder')"
                    class="max-h-40 w-full resize-none rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    @keydown="onKeydown"
                />
                <Button
                    size="icon"
                    :aria-label="$t('chat.send')"
                    :disabled="pending !== null || draft.trim() === ''"
                    @click="send()"
                >
                    <Spinner v-if="pending !== null" />
                    <Send v-else class="size-4" />
                </Button>
            </div>
            <p v-if="locked" class="text-xs text-muted-foreground">
                {{ $t('chat.lockedHelp') }}
            </p>
        </div>
    </section>
</template>
