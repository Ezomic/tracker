<script setup lang="ts">
import { ExternalLink } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import type { ClaudeSpend } from '@/types';

defineProps<{ spend: ClaudeSpend }>();

const { t } = useI18n();

function money(dollars: number): string {
    if (dollars > 0 && dollars < 0.01) {
        return '< $0.01';
    }

    return `$${dollars.toFixed(2)}`;
}

function since(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function features(values: Record<string, number>): string {
    return Object.entries(values)
        .map(
            ([feature, dollars]) =>
                `${t(`claudeSpend.features.${feature}`)} ${money(dollars)}`,
        )
        .join(' · ');
}
</script>

<template>
    <div class="grid gap-3">
        <div class="grid grid-cols-2 gap-3">
            <div>
                <p class="text-xs text-muted-foreground">
                    {{ $t('claudeSpend.month') }}
                </p>
                <p class="text-2xl font-semibold tabular-nums">
                    {{ money(spend.month) }}
                </p>
            </div>
            <div>
                <p class="text-xs text-muted-foreground">
                    {{ $t('claudeSpend.total') }}
                </p>
                <p class="text-2xl font-semibold tabular-nums">
                    {{ money(spend.total) }}
                </p>
            </div>
        </div>

        <ul v-if="spend.projects.length > 0" class="grid gap-2">
            <li
                v-for="project in spend.projects"
                :key="project.key ?? 'none'"
                class="grid gap-0.5"
            >
                <div class="flex items-center gap-2 text-sm">
                    <span
                        class="size-2 shrink-0 rounded-full bg-muted-foreground"
                        :style="
                            project.color
                                ? { backgroundColor: project.color }
                                : undefined
                        "
                    />
                    <span class="min-w-0 flex-1 truncate">
                        {{ project.name ?? $t('claudeSpend.noProject') }}
                    </span>
                    <span class="tabular-nums">{{ money(project.month) }}</span>
                    <span
                        class="w-16 text-right text-xs text-muted-foreground tabular-nums"
                    >
                        {{ money(project.total) }}
                    </span>
                </div>
                <p
                    v-if="Object.keys(project.features).length > 0"
                    class="pl-4 text-xs text-muted-foreground"
                >
                    {{ features(project.features) }}
                </p>
            </li>
        </ul>
        <p v-else class="text-sm text-muted-foreground">
            {{ $t('claudeSpend.nothing') }}
        </p>

        <div
            class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground"
        >
            <span>
                {{ $t('claudeSpend.agentRuns', { n: spend.agentRuns }) }}
                <template v-if="spend.since">
                    ·
                    {{ $t('claudeSpend.since', { date: since(spend.since) }) }}
                </template>
            </span>
            <a
                href="https://platform.claude.com/usage"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 underline hover:text-foreground"
            >
                {{ $t('claudeSpend.bill') }}
                <ExternalLink class="size-3" />
            </a>
        </div>
    </div>
</template>
