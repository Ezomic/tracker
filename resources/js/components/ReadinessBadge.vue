<script setup lang="ts">
import { CircleAlert, CircleCheck } from '@lucide/vue';
import { computed } from 'vue';

const props = defineProps<{
    ready: boolean;
    score: number | null;
}>();

const tone = computed(() => {
    if (props.score === null) {
        return '';
    }

    if (props.score >= 80) {
        return 'text-emerald-600 dark:text-emerald-400';
    }

    return props.score >= 40
        ? 'text-amber-600 dark:text-amber-400'
        : 'text-red-600 dark:text-red-400';
});
</script>

<template>
    <span
        class="inline-flex shrink-0 items-center"
        :title="ready ? $t('board.ready') : $t('board.needsInfo')"
    >
        <span
            v-if="score !== null"
            class="text-xs font-medium tabular-nums"
            :class="tone"
            :aria-label="$t('board.readinessScore', { score })"
        >
            {{ score }}%
        </span>
        <CircleCheck
            v-else-if="ready"
            class="size-3.5 text-emerald-600 dark:text-emerald-400"
            :aria-label="$t('board.ready')"
        />
        <CircleAlert
            v-else
            class="size-3.5 text-amber-600 dark:text-amber-400"
            :aria-label="$t('board.needsInfo')"
        />
    </span>
</template>
