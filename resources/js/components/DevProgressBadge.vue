<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { devStage } from '@/lib/devProgress';

const props = defineProps<{
    percent: number;
}>();

const { t } = useI18n();

const title = computed(() => t(`board.devStage.${devStage(props.percent)}`));
</script>

<template>
    <span
        class="shrink-0 text-xs font-medium text-sky-600 tabular-nums dark:text-sky-400"
        :title="title"
        :aria-label="$t('board.devProgress', { percent })"
    >
        {{ percent }}%
    </span>
</template>
