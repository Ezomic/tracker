<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    MessageSquarePlus,
    Sparkles,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import ImproveTicketDialog from '@/components/ImproveTicketDialog.vue';
import ReadinessBadge from '@/components/ReadinessBadge.vue';
import ReadinessQuestions from '@/components/ReadinessQuestions.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { ReadinessAnswer } from '@/lib/readinessAnswers';
import { comment, store } from '@/routes/issues/readiness';
import type { IssueReadiness } from '@/types';

const props = defineProps<{
    identifier: string;
    readiness: IssueReadiness | null;
    canCheck: boolean;
    description: string;
}>();

defineEmits<{
    improved: [description: string];
    answered: [answers: ReadinessAnswer[]];
}>();

const page = usePage();
const error = computed(() => page.props.errors?.readiness);
const busy = ref<'check' | 'post' | null>(null);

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
                <CircleAlert
                    v-else
                    class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
                />
                <div class="grid gap-1">
                    <p class="flex items-center gap-2 text-sm font-medium">
                        {{
                            readiness.ready
                                ? $t('readiness.ready')
                                : $t('readiness.notReady')
                        }}
                        <ReadinessBadge
                            v-if="readiness.score !== null"
                            :ready="readiness.ready"
                            :score="readiness.score"
                        />
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ readiness.summary }}
                    </p>
                </div>
            </div>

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

            <div v-if="readiness.questions.length > 0" class="grid gap-1">
                <p class="text-xs font-medium text-muted-foreground">
                    {{ $t('readiness.questions') }}
                </p>
                <ReadinessQuestions
                    :questions="readiness.questions"
                    :suggestions="readiness.suggestions"
                    :can-answer="canCheck"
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
            v-if="canCheck"
            :identifier="identifier"
            :description="description"
            :emphasised="readiness !== null && !readiness.ready"
            @accept="(text) => $emit('improved', text)"
        />
    </section>
</template>
