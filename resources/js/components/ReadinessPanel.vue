<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    MessageSquarePlus,
    Play,
    Plus,
    Sparkles,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import ImproveTicketDialog from '@/components/ImproveTicketDialog.vue';
import ReadinessBadge from '@/components/ReadinessBadge.vue';
import ReadinessBlockerSuggestions from '@/components/ReadinessBlockerSuggestions.vue';
import ReadinessQuestions from '@/components/ReadinessQuestions.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { listed, planOrder } from '@/lib/agentPlan';
import type { ReadinessAnswer } from '@/lib/readinessAnswers';
import { comment, store } from '@/routes/issues/readiness';
import type { IssueReadiness, ReadinessRating } from '@/types';

const props = defineProps<{
    identifier: string;
    readiness: IssueReadiness | null;
    canCheck: boolean;
    /** May edit the ticket, so may link it to the tickets it waits on. */
    canLink?: boolean;
    description: string;
    /** Claude is working accepted answers into the ticket. */
    answering?: boolean;
    /** Why the answers were listed under Decisions instead. */
    answerError?: string | null;
    /** Claude is building the ticket: nothing may rewrite it now. */
    locked?: boolean;
}>();

const page = usePage();
const { t } = useI18n();
const error = computed(() => page.props.errors?.readiness);

const verdict = computed(() => {
    if (props.readiness?.ready) {
        return t('readiness.ready');
    }

    return props.readiness?.canStart
        ? t('readiness.canStart')
        : t('readiness.notReady');
});

const ratingTone: Record<ReadinessRating, string> = {
    met: 'text-emerald-600 dark:text-emerald-400',
    partial: 'text-amber-600 dark:text-amber-400',
    missing: 'text-red-600 dark:text-red-400',
    'n/a': 'text-muted-foreground',
};
const busy = ref<'check' | 'post' | null>(null);

const emit = defineEmits<{
    improved: [description: string];
    answered: [answers: ReadinessAnswer[]];
}>();

function advice(key: string): string | null {
    return props.readiness?.advice?.[key] || null;
}

// Claude may reword advice while working it in, so remember what was taken
// until the next check, besides finding it word for word in the text.
const taken = ref<string[]>([]);

watch(
    () => props.readiness,
    () => {
        taken.value = [];
    },
);

function added(key: string): boolean {
    const text = advice(key);

    return (
        text !== null &&
        (taken.value.includes(key) || props.description.includes(text))
    );
}

function addAdvice(key: string): void {
    const text = advice(key);

    if (text !== null && !props.answering && !props.locked) {
        taken.value = [...taken.value, key];
        emit('answered', [
            { question: t(`readiness.criteria.${key}`), answer: text },
        ]);
    }
}

function send(url: string, kind: 'check' | 'post'): void {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onStart: () => {
                busy.value = kind;
            },
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

function check(): void {
    send(store({ issue: props.identifier }).url, 'check');
}

function postQuestions(): void {
    send(comment({ issue: props.identifier }).url, 'post');
}

/** "Built in app, then admin once app is built." */
const plan = computed((): string | null => {
    if (!props.readiness?.repositories.length) {
        return null;
    }

    const order = planOrder(
        props.readiness.repositories,
        props.readiness.repositorySteps ?? [],
    );
    const and = t('agent.and');

    return (
        [
            t('readiness.planFirst', {
                repositories: listed(order.first, and),
            }),
            ...order.then.map((step) =>
                t('readiness.planThen', {
                    repository: step.repository,
                    after: listed(step.after, and),
                }),
            ),
        ].join(', ') + '.'
    );
});

const checkedAt = computed(() =>
    props.readiness
        ? new Date(props.readiness.checkedAt).toLocaleString(undefined, {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          })
        : '',
);
</script>

<template>
    <section class="grid gap-3 rounded-lg border border-border p-3">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-xs font-medium text-muted-foreground">
                {{ $t('readiness.title') }}
            </h2>
            <Button
                v-if="canCheck"
                size="sm"
                variant="outline"
                :disabled="busy !== null"
                @click="check"
            >
                <Spinner v-if="busy === 'check'" />
                <Sparkles v-else class="size-3.5" />
                {{
                    readiness
                        ? $t('readiness.checkAgain')
                        : $t('readiness.check')
                }}
            </Button>
        </div>

        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

        <p v-if="!readiness" class="text-sm text-muted-foreground">
            {{ $t('readiness.none') }}
        </p>

        <template v-else>
            <div class="flex items-start gap-2">
                <CircleCheck
                    v-if="readiness.ready"
                    class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                />
                <Play
                    v-else-if="readiness.canStart"
                    class="mt-0.5 size-4 shrink-0 fill-current text-sky-600 dark:text-sky-400"
                />
                <CircleAlert
                    v-else
                    class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
                />
                <div class="grid gap-1">
                    <p class="flex items-center gap-2 text-sm font-medium">
                        {{ verdict }}
                        <ReadinessBadge
                            v-if="readiness.score !== null"
                            :ready="readiness.ready"
                            :score="readiness.score"
                        />
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ readiness.summary }}
                    </p>
                    <p v-if="plan" class="text-xs text-muted-foreground">
                        {{ plan }}
                    </p>
                </div>
            </div>

            <ul v-if="readiness.criteria" class="grid gap-1 text-sm">
                <li
                    v-for="(rating, key) in readiness.criteria"
                    :key="key"
                    class="grid gap-1"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span>{{ $t(`readiness.criteria.${key}`) }}</span>
                        <span class="text-xs" :class="ratingTone[rating]">
                            {{ $t(`readiness.ratings.${rating}`) }}
                        </span>
                    </div>
                    <div
                        v-if="advice(key)"
                        class="grid gap-1 rounded-md bg-muted/50 px-2 py-1.5 text-xs"
                    >
                        <p class="text-muted-foreground">
                            <span class="font-medium text-foreground">
                                {{ $t('readiness.adviceLabel') }}
                            </span>
                            {{ advice(key) }}
                        </p>
                        <p
                            v-if="added(key)"
                            class="text-emerald-600 dark:text-emerald-400"
                        >
                            {{ $t('readiness.adviceAdded') }}
                        </p>
                        <Button
                            v-else-if="canCheck"
                            size="sm"
                            variant="ghost"
                            class="h-6 justify-self-start px-1.5 text-xs"
                            :disabled="answering || locked"
                            @click="addAdvice(key)"
                        >
                            <Plus class="size-3" />
                            {{ $t('readiness.addAdvice') }}
                        </Button>
                    </div>
                </li>
            </ul>

            <ReadinessBlockerSuggestions
                :identifier="identifier"
                :suggestions="readiness.blockerSuggestions ?? []"
                :can-link="canLink ?? false"
            />

            <div v-if="readiness.missing.length > 0" class="grid gap-1">
                <p class="text-xs font-medium text-muted-foreground">
                    {{ $t('readiness.missing') }}
                </p>
                <ul class="list-disc space-y-0.5 pl-5 text-sm">
                    <li v-for="item in readiness.missing" :key="item">
                        {{ item }}
                    </li>
                </ul>
            </div>

            <p v-if="answerError" class="text-xs text-destructive" role="alert">
                {{ answerError }}
            </p>

            <div v-if="readiness.questions.length > 0" class="grid gap-1">
                <p class="text-xs font-medium text-muted-foreground">
                    {{ $t('readiness.questions') }}
                </p>
                <ReadinessQuestions
                    :questions="readiness.questions"
                    :suggestions="readiness.suggestions"
                    :kinds="readiness.questionKinds"
                    :repositories="readiness.questionRepositories"
                    :can-answer="canCheck"
                    :answering="answering || locked"
                    @answer="(answers) => $emit('answered', answers)"
                />
                <Button
                    v-if="canCheck && !readiness.posted"
                    size="sm"
                    variant="ghost"
                    class="justify-self-start"
                    :disabled="busy !== null"
                    @click="postQuestions"
                >
                    <Spinner v-if="busy === 'post'" />
                    <MessageSquarePlus v-else class="size-3.5" />
                    {{ $t('readiness.postQuestions') }}
                </Button>
                <p
                    v-else-if="readiness.posted"
                    class="text-xs text-muted-foreground"
                >
                    {{ $t('readiness.posted') }}
                </p>
            </div>

            <p
                v-if="readiness.stale"
                class="text-xs text-amber-700 dark:text-amber-400"
            >
                {{ $t('readiness.stale') }}
            </p>
            <p class="text-xs text-muted-foreground">
                {{
                    readiness.checkedBy
                        ? $t('readiness.checkedBy', {
                              name: readiness.checkedBy,
                              date: checkedAt,
                          })
                        : $t('readiness.checkedAt', { date: checkedAt })
                }}
            </p>
        </template>

        <ImproveTicketDialog
            v-if="canCheck && !locked"
            :identifier="identifier"
            :description="description"
            :emphasised="readiness !== null && !readiness.ready"
            @accept="(text) => $emit('improved', text)"
        />
    </section>
</template>
