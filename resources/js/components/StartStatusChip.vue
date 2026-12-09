<script setup lang="ts">
import { CircleAlert, Lock, Play } from '@lucide/vue';
import type { StartStatus } from '@/lib/startStatus';

defineProps<{
    status: Exclude<StartStatus, null>;
    blockedBy?: string[] | null;
}>();
</script>

<template>
    <span
        class="inline-flex max-w-full items-center gap-1 self-start text-[11px] font-medium"
        :class="{
            'text-sky-600 dark:text-sky-400': status === 'start',
            'text-muted-foreground': status === 'blocked',
            'text-amber-600 dark:text-amber-400': status === 'info',
        }"
        :data-start-status="status"
    >
        <Play v-if="status === 'start'" class="size-3 shrink-0 fill-current" />
        <Lock v-else-if="status === 'blocked'" class="size-3 shrink-0" />
        <CircleAlert v-else class="size-3 shrink-0" />
        <span class="truncate">
            <template v-if="status === 'start'">{{
                $t('board.canStart')
            }}</template>
            <template v-else-if="status === 'blocked'">{{
                $t('board.waitsFor', { tickets: (blockedBy ?? []).join(', ') })
            }}</template>
            <template v-else>{{ $t('board.needsInfo') }}</template>
        </span>
    </span>
</template>
