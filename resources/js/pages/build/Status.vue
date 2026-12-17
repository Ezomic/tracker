<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { ArrowLeft, ExternalLink, Server, TriangleAlert } from '@lucide/vue';
import { computed, onUnmounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import type { BuildRun, BuildStatus } from '@/lib/buildStatus';
import {
    formatMinutes,
    minutesSince,
    runClock,
    runnerState,
    runTarget,
} from '@/lib/buildStatus';
import { board } from '@/routes/issues';

const props = defineProps<{
    status: BuildStatus;
    refreshSeconds: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Board', href: board() }],
    },
});

// Inertia slows the poll down in a background tab by itself.
usePoll(props.refreshSeconds * 1000, { only: ['status'] });

// The clocks tick between polls.
const now = ref(Date.now());
const ticker = setInterval(() => (now.value = Date.now()), 15000);
onUnmounted(() => clearInterval(ticker));

const runnerTone: Record<string, string> = {
    busy: 'bg-amber-500',
    idle: 'bg-emerald-500',
    offline: 'bg-muted-foreground/40',
};

const counts = computed(() => ({
    busy: props.status.runners.filter((r) => runnerState(r) === 'busy').length,
    idle: props.status.runners.filter((r) => runnerState(r) === 'idle').length,
    offline: props.status.runners.filter((r) => runnerState(r) === 'offline')
        .length,
    running: props.status.runs.filter((r) => r.status === 'in_progress').length,
    waiting: props.status.runs.filter((r) => r.status !== 'in_progress').length,
}));

const runsByRepository = computed(() =>
    props.status.repositories.map((repository) => ({
        repository,
        runs: props.status.runs.filter((run) => run.repository === repository),
    })),
);

function clock(run: BuildRun): string {
    const { minutes } = runClock(run, now.value);

    return minutes === null ? '' : formatMinutes(minutes);
}

function since(iso: string | null): string {
    const minutes = minutesSince(iso, now.value);

    return minutes === null ? '' : formatMinutes(minutes);
}

function waitingJobs(run: BuildRun) {
    return run.jobs.filter(
        (job) => job.status === 'queued' || job.status === 'waiting',
    );
}

const updated = computed(() =>
    new Date(props.status.fetchedAt).toLocaleTimeString(),
);
</script>

<template>
    <Head :title="$t('build.title')" />

    <div class="space-y-6 px-4 py-6">
        <Link
            :href="board()"
            class="flex w-fit items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        >
            <ArrowLeft class="size-4" />
            {{ $t('build.backToBoard') }}
        </Link>

        <Heading
            :title="$t('build.title')"
            :description="$t('build.description')"
        />

        <p class="-mt-4 text-xs text-muted-foreground">
            {{
                $t('build.updated', { time: updated, seconds: refreshSeconds })
            }}
        </p>

        <Alert v-if="!status.available">
            <AlertDescription>{{ $t('build.unavailable') }}</AlertDescription>
        </Alert>

        <Alert
            v-for="problem in status.problems"
            :key="problem.source"
            variant="destructive"
        >
            <TriangleAlert class="size-4" />
            <AlertTitle>{{ problem.source }}</AlertTitle>
            <AlertDescription>
                <template v-if="problem.permission">
                    {{
                        $t('build.missingPermission', {
                            permission: problem.permission,
                        })
                    }}
                </template>
                <template v-else>
                    {{
                        $t('build.githubFailed', {
                            status: problem.status ?? '—',
                        })
                    }}
                </template>
            </AlertDescription>
        </Alert>

        <div v-if="status.available" class="flex flex-wrap gap-2 text-xs">
            <Badge variant="outline">{{
                $t('build.count.busy', { count: counts.busy })
            }}</Badge>
            <Badge variant="outline">{{
                $t('build.count.idle', { count: counts.idle })
            }}</Badge>
            <Badge variant="outline">{{
                $t('build.count.offline', { count: counts.offline })
            }}</Badge>
            <Badge variant="outline">{{
                $t('build.count.running', { count: counts.running })
            }}</Badge>
            <Badge variant="outline">{{
                $t('build.count.waiting', { count: counts.waiting })
            }}</Badge>
        </div>

        <section v-if="status.available" class="space-y-2">
            <h2 class="flex items-center gap-2 text-sm font-semibold">
                <Server class="size-4" />
                {{ $t('build.runners') }}
            </h2>
            <p
                v-if="status.runners.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ $t('build.noRunners') }}
            </p>
            <div
                v-else
                class="overflow-x-auto rounded-lg border border-sidebar-border/70"
            >
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/40 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.runner') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.state') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.job') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.ticket') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.running') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="runner in status.runners"
                            :key="`${runner.scope}:${runner.id}`"
                            class="border-t border-sidebar-border/70"
                        >
                            <td class="px-3 py-2">
                                <div class="font-mono text-xs">
                                    {{ runner.name }}
                                </div>
                                <div class="text-[11px] text-muted-foreground">
                                    {{
                                        runner.scope === 'organization'
                                            ? $t('build.orgRunner')
                                            : runner.scope
                                    }}
                                    ·
                                    {{
                                        runner.labels
                                            .filter((l) => l !== 'self-hosted')
                                            .join(', ')
                                    }}
                                </div>
                            </td>
                            <td class="px-3 py-2">
                                <span
                                    class="inline-flex items-center gap-1.5 text-xs"
                                >
                                    <span
                                        class="size-2 rounded-full"
                                        :class="runnerTone[runnerState(runner)]"
                                    />
                                    {{
                                        $t(
                                            `build.runnerState.${runnerState(runner)}`,
                                        )
                                    }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <a
                                    v-if="runner.job"
                                    :href="runner.job.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex items-center gap-1 hover:underline"
                                >
                                    {{ runner.job.repository.split('/')[1] }} ·
                                    {{ runner.job.workflow }} ·
                                    {{ runner.job.name }}
                                    <ExternalLink class="size-3" />
                                </a>
                                <span
                                    v-else-if="runner.busy"
                                    class="text-muted-foreground"
                                >
                                    {{ $t('build.unknownJob') }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <Link
                                    v-if="runner.job?.ticket"
                                    :href="runner.job.ticket.url"
                                    class="font-mono hover:underline"
                                    :title="runner.job.ticket.title"
                                >
                                    {{ runner.job.ticket.key }}
                                </Link>
                            </td>
                            <td class="px-3 py-2 text-xs tabular-nums">
                                {{
                                    runner.job
                                        ? since(runner.job.startedAt)
                                        : ''
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-for="group in status.available ? runsByRepository : []"
            :key="group.repository"
            class="space-y-2"
        >
            <h2 class="flex items-center gap-2 text-sm font-semibold">
                <a
                    :href="`https://github.com/${group.repository}/actions`"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex items-center gap-1 hover:underline"
                >
                    {{ group.repository }}
                    <ExternalLink class="size-3" />
                </a>
                <span class="text-xs font-normal text-muted-foreground">
                    {{ $t('build.runCount', { count: group.runs.length }) }}
                </span>
            </h2>
            <p
                v-if="group.runs.length === 0"
                class="text-sm text-muted-foreground"
            >
                {{ $t('build.noRuns') }}
            </p>
            <div
                v-else
                class="overflow-x-auto rounded-lg border border-sidebar-border/70"
            >
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/40 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.workflow') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.branch') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.ticket') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.state') }}
                            </th>
                            <th class="px-3 py-2 font-medium">
                                {{ $t('build.col.time') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="run in group.runs"
                            :key="run.id"
                            class="border-t border-sidebar-border/70 align-top"
                        >
                            <td class="px-3 py-2">
                                <a
                                    :href="run.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex items-center gap-1 font-medium hover:underline"
                                >
                                    {{ run.workflow }}
                                    <ExternalLink class="size-3" />
                                </a>
                                <div class="text-[11px] text-muted-foreground">
                                    {{ run.event }}
                                </div>
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <a
                                    v-if="runTarget(run).pullRequest"
                                    :href="`https://github.com/${run.repository}/pull/${runTarget(run).pullRequest}`"
                                    target="_blank"
                                    rel="noopener"
                                    class="hover:underline"
                                >
                                    #{{ runTarget(run).pullRequest }}
                                </a>
                                <span
                                    class="ml-1 font-mono text-muted-foreground"
                                    >{{ run.branch }}</span
                                >
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <Link
                                    v-if="run.ticket"
                                    :href="run.ticket.url"
                                    class="font-mono hover:underline"
                                    :title="run.ticket.title"
                                >
                                    {{ run.ticket.key }}
                                </Link>
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <Badge
                                    :variant="
                                        run.status === 'in_progress'
                                            ? 'default'
                                            : 'secondary'
                                    "
                                    class="h-5 px-1.5 text-[10px] font-normal"
                                >
                                    {{ $t(`build.runStatus.${run.status}`) }}
                                </Badge>
                                <div
                                    v-if="waitingJobs(run).length"
                                    class="mt-1 text-[11px] text-muted-foreground"
                                >
                                    {{
                                        $t('build.jobsWaiting', {
                                            count: waitingJobs(run).length,
                                        })
                                    }}
                                </div>
                            </td>
                            <td
                                class="px-3 py-2 text-xs whitespace-nowrap tabular-nums"
                            >
                                {{
                                    $t(
                                        `build.clock.${runClock(run, now).kind}`,
                                        { time: clock(run) },
                                    )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
