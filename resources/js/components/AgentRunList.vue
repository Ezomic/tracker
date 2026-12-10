<script setup lang="ts">
import { Bot } from '@lucide/vue';
import type { AgentRunSummary } from '@/lib/agentRuns';
import {
    agentRunRepository,
    agentRunState,
    agentRunTone,
} from '@/lib/agentRuns';

defineProps<{
    runs?: AgentRunSummary[] | null;
}>();

function startedAt(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}
</script>

<template>
    <a
        v-for="run in runs ?? []"
        :key="`${run.url}-${run.startedAt}`"
        :href="run.url"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        data-test="agent-run"
    >
        <Bot class="size-4 shrink-0" />
        <span class="truncate">
            {{ $t('issue.agentRun') }}
            <template v-if="agentRunRepository(run)">
                · {{ agentRunRepository(run) }}
            </template>
            · {{ startedAt(run.startedAt) }}
        </span>
        <span
            v-if="agentRunState(run.state)"
            class="shrink-0 rounded-full border px-1.5 py-px text-[11px] leading-4 font-medium"
            :class="agentRunTone[agentRunState(run.state)!]"
            :data-agent-run-state="agentRunState(run.state)"
        >
            {{ $t(`issue.agentRunState.${agentRunState(run.state)}`) }}
        </span>
    </a>
</template>
