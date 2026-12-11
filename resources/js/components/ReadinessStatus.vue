<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    Lock,
    MessageSquarePlus,
    Play,
    Sparkles,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ImproveTicketDialog from '@/components/ImproveTicketDialog.vue';
import ReadinessBadge from '@/components/ReadinessBadge.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { Blocker } from '@/lib/agentContext';
import { listed, planOrder } from '@/lib/agentPlan';
import { clearCount } from '@/lib/chatThread';
import { show } from '@/routes/issues';
import { comment, store } from '@/routes/issues/readiness';
import type { IssueReadiness, ReadinessRating } from '@/types';

const props = defineProps<{
    identifier: string;
    readiness: IssueReadiness | null;
    canCheck: boolean;
    /** Unfinished tickets this one is linked as blocked by. */
    blockers: Blocker[];
    description: string;
    /** Claude is building the ticket: nothing may rewrite it now. */
    locked?: boolean;
}>();

defineEmits<{ improved: [description: string] }>();

const page = usePage();
const { t } = useI18n();
const error = computed(() => page.props.errors?.readiness);
const busy = ref<'check' | 'post' | null>(null);

const verdict = computed(() => {
    if (props.blockers.length > 0) {
        return t('readiness.blocked');
    }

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

const counted = computed(() =>
    props.readiness?.criteria ? clearCount(props.readiness.criteria) : null,
);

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
    <section
        class="grid content-start gap-3 rounded-lg border border-border p-3"
        data-test="readiness-status"
    >
        <h2 class="text-xs font-medium text-muted-foreground">
            {{ $t('readiness.title') }}
        </h2>

        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

        <div
            v-if="blockers.length > 0"
            class="grid gap-1 rounded-md bg-amber-500/10 px-2 py-1.5 text-xs text-amber-800 dark:text-amber-300"
        >
            <p class="flex items-center gap-1.5 font-medium">
                <Lock class="size-3.5" />
                {{ $t('readiness.blockedBy') }}
            </p>
            <Link
                v-for="blocker in blockers"
                :key="blocker.identifier"
                :href="show({ issue: blocker.identifier }).url"
                class="truncate hover:underline"
            >
                <span class="font-mono">{{ blocker.identifier }}</span>
                {{ blocker.title }}
            </Link>
        </div>

        <p v-if="!readiness" class="text-sm text-muted-foreground">
            {{ $t('readiness.none') }}
        </p>

        <template v-else>
            <div class="flex items-start gap-2">
                <CircleCheck
                    v-if="readiness.ready && blockers.length === 0"
                    class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                />
                <Play
                    v-else-if="readiness.canStart && blockers.length === 0"
                    class="mt-0.5 size-4 shrink-0 fill-current text-sky-600 dark:text-sky-400"
                />
                <CircleAlert
                    v-else
                    class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
                />
                <div class="grid gap-0.5">
                    <p class="flex items-center gap-2 text-sm font-medium">
                        {{ verdict }}
                        <ReadinessBadge
                            v-if="readiness.score !== null"
                            :ready="readiness.ready"
                            :score="readiness.score"
                        />
                    </p>
                    <p v-if="counted" class="text-xs text-muted-foreground">
                        {{ $t('readiness.clearCount', counted) }}
                    </p>
                </div>
            </div>

            <p class="text-sm text-muted-foreground">
                {{ readiness.summary }}
            </p>

            <p v-if="plan" class="text-xs text-muted-foreground">
                {{ plan }}
            </p>

            <ul
                v-if="readiness.criteria"
                class="grid gap-0.5 border-t border-border pt-2 text-xs"
            >
                <li
                    v-for="(rating, key) in readiness.criteria"
                    :key="key"
                    class="flex items-center justify-between gap-2"
                >
                    <span>{{ $t(`readiness.criteria.${key}`) }}</span>
                    <span :class="ratingTone[rating]">
                        {{ $t(`readiness.ratings.${rating}`) }}
                    </span>
                </li>
            </ul>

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

        <div v-if="canCheck" class="grid gap-1.5">
            <Button
                size="sm"
                variant="outline"
                :disabled="busy !== null"
                @click="send(store({ issue: identifier }).url, 'check')"
            >
                <Spinner v-if="busy === 'check'" />
                <Sparkles v-else class="size-3.5" />
                {{
                    readiness
                        ? $t('readiness.checkAgain')
                        : $t('readiness.check')
                }}
            </Button>
            <Button
                v-if="
                    readiness &&
                    readiness.questions.length > 0 &&
                    !readiness.posted
                "
                size="sm"
                variant="ghost"
                :disabled="busy !== null"
                @click="send(comment({ issue: identifier }).url, 'post')"
            >
                <Spinner v-if="busy === 'post'" />
                <MessageSquarePlus v-else class="size-3.5" />
                {{ $t('readiness.postQuestions') }}
            </Button>
            <ImproveTicketDialog
                v-if="!locked"
                :identifier="identifier"
                :description="description"
                :emphasised="false"
                @accept="(text) => $emit('improved', text)"
            />
        </div>
    </section>
</template>
