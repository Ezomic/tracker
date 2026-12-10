<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    CircleCheck,
    CircleDashed,
    CircleMinus,
    CircleX,
    ExternalLink,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import type { ActiveAgentRun, AgentRunJob } from '@/lib/agentProgress';
import {
    currentStep,
    minutesSince,
    requestAgentProgress,
    stepState,
} from '@/lib/agentProgress';
import { progress as progressRoute } from '@/routes/issues/agent';

const props = defineProps<{
    identifier: string;
    run: ActiveAgentRun;
}>();

/** How often the tab asks; the server asks GitHub at most this often too. */
const POLL_MS = 10000;

const jobs = ref<AgentRunJob[] | null>(null);
const unreadable = ref(false);
const now = ref(Date.now());
let timer: ReturnType<typeof setTimeout> | undefined;
// Set on leaving the page, so an answer that arrives later changes nothing.
let disposed = false;

const minutes = computed(() => minutesSince(props.run.startedAt, now.value));
const working = computed(() =>
    jobs.value === null ? null : currentStep(jobs.value),
);
const repository = computed(() =>
    props.run.repository.slice(props.run.repository.lastIndexOf('/') + 1),
);

// One request at a time: the next waits until this one is answered.
async function poll(): Promise<void> {
    now.value = Date.now();
    const answer = await requestAgentProgress(
        progressRoute({ issue: props.identifier }).url,
    );

    if (disposed) {
        return;
    }

    if (answer === null) {
        unreadable.value = true;
    } else if (answer.run === null) {
        // The run has ended: the page reloads, which unlocks the ticket and shows the result.
        router.reload();

        return;
    } else {
        unreadable.value = answer.jobs === null;
        jobs.value = answer.jobs ?? jobs.value;
    }

    timer = setTimeout(() => void poll(), POLL_MS);
}

onMounted(() => void poll());
onBeforeUnmount(() => {
    disposed = true;
    clearTimeout(timer);
});
</script>

<template>
    <section
        class="grid gap-3 rounded-xl border border-sky-500/30 bg-sky-500/5 p-4"
        data-test="agent-progress"
    >
        <div class="flex flex-wrap items-center gap-2">
            <Spinner class="size-4 text-sky-600 dark:text-sky-400" />
            <p class="text-sm font-medium">
                {{ $t('agent.building', { repository, minutes }) }}
            </p>
            <a
                :href="run.url"
                target="_blank"
                rel="noopener noreferrer"
                class="ml-auto inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
            >
                {{ $t('agent.openRun') }}
                <ExternalLink class="size-3" />
            </a>
        </div>

        <p
            v-if="working"
            class="text-xs text-muted-foreground"
            aria-live="polite"
        >
            {{
                $t('agent.workingOn', {
                    job: working.job,
                    step: working.step ?? '…',
                })
            }}
        </p>

        <ol v-if="jobs && jobs.length > 0" class="grid gap-2">
            <li v-for="job in jobs" :key="job.name" class="grid gap-1">
                <div class="flex items-center gap-2 text-sm">
                    <Spinner
                        v-if="stepState(job) === 'running'"
                        class="size-3.5"
                    />
                    <CircleCheck
                        v-else-if="stepState(job) === 'done'"
                        class="size-3.5 text-emerald-600 dark:text-emerald-400"
                    />
                    <CircleX
                        v-else-if="stepState(job) === 'failed'"
                        class="size-3.5 text-destructive"
                    />
                    <CircleMinus
                        v-else-if="stepState(job) === 'skipped'"
                        class="size-3.5 text-muted-foreground"
                    />
                    <CircleDashed
                        v-else
                        class="size-3.5 text-muted-foreground"
                    />
                    <span
                        :class="
                            stepState(job) === 'waiting'
                                ? 'text-muted-foreground'
                                : ''
                        "
                        >{{ job.name }}</span
                    >
                    <span class="sr-only">{{
                        $t(`agent.stepState.${stepState(job)}`)
                    }}</span>
                </div>
                <ul
                    v-if="stepState(job) === 'running'"
                    class="ml-5 grid gap-0.5 text-xs"
                >
                    <li
                        v-for="(step, index) in job.steps"
                        :key="`${index}-${step.name}`"
                        class="flex items-center gap-1.5"
                        :class="
                            stepState(step) === 'running'
                                ? 'font-medium text-foreground'
                                : 'text-muted-foreground'
                        "
                    >
                        <Spinner
                            v-if="stepState(step) === 'running'"
                            class="size-3"
                        />
                        <CircleCheck
                            v-else-if="stepState(step) === 'done'"
                            class="size-3 text-emerald-600 dark:text-emerald-400"
                        />
                        <CircleX
                            v-else-if="stepState(step) === 'failed'"
                            class="size-3 text-destructive"
                        />
                        <CircleDashed v-else class="size-3" />
                        {{ step.name }}
                        <span class="sr-only">{{
                            $t(`agent.stepState.${stepState(step)}`)
                        }}</span>
                    </li>
                </ul>
            </li>
        </ol>

        <p v-if="unreadable" class="text-xs text-muted-foreground">
            {{ $t('agent.progressUnreadable') }}
        </p>
        <p class="text-xs text-muted-foreground">
            {{ $t('agent.locked') }}
        </p>
    </section>
</template>
