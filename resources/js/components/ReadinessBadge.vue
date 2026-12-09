<script setup lang="ts">
import { CircleAlert, CircleCheck, Play } from '@lucide/vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = withDefaults(
    defineProps<{
        ready: boolean;
        score: number | null;
        canStart?: boolean;
    }>(),
    { canStart: false },
);

const { t } = useI18n();

// Not ready, but enough to begin: the dev agent can start on assumptions.
const startable = computed(() => !props.ready && props.canStart);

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

const title = computed(() => {
    if (props.ready) {
        return t('board.ready');
    }

    return startable.value ? t('board.canStart') : t('board.needsInfo');
});
</script>

<template>
    <span class="inline-flex shrink-0 items-center gap-0.5" :title="title">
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
            v-else-if="!startable"
            class="size-3.5 text-amber-600 dark:text-amber-400"
            :aria-label="$t('board.needsInfo')"
        />
        <Play
            v-if="startable"
            class="size-3 fill-current text-sky-600 dark:text-sky-400"
            :aria-label="$t('board.canStart')"
        />
    </span>
</template>
