<script setup lang="ts">
import { Bot } from '@lucide/vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { AgentRunSummary } from '@/lib/agentRuns';
import {
    agentRunRepository,
    agentRunState,
    agentRunTone,
} from '@/lib/agentRuns';
import { formatDateTime } from '@/lib/utils';

const props = defineProps<{
    runs?: AgentRunSummary[] | null;
}>();

const { t, locale } = useI18n();

const rows = computed(() =>
    (props.runs ?? []).map((run) => {
        const state = agentRunState(run.state);

        return {
            run,
            state,
            repository: agentRunRepository(run),
            startedAt: formatDateTime(run.startedAt, locale.value),
            title: run.finishedAt
                ? t('issue.agentRunFinishedAt', {
                      time: formatDateTime(run.finishedAt, locale.value),
                  })
                : undefined,
        };
    }),
);
</script>

<template>
    <a
        v-for="row in rows"
        :key="`${row.run.url}-${row.run.startedAt}`"
        :href="row.run.url"
        :title="row.title"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        data-test="agent-run"
    >
        <Bot class="size-4 shrink-0" />
        <span class="truncate">
            {{ $t('issue.agentRun') }}
            <template v-if="row.repository">
                <span aria-hidden="true"> · </span>{{ row.repository }}
            </template>
            <span aria-hidden="true"> · </span>{{ row.startedAt }}
        </span>
        <span
            v-if="row.state"
            class="shrink-0 rounded-full border px-1.5 py-px text-[11px] leading-4 font-medium"
            :class="agentRunTone[row.state]"
            :data-agent-run-state="row.state"
        >
            {{ $t(`issue.agentRunState.${row.state}`) }}
        </span>
    </a>
</template>
