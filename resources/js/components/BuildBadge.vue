<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { BuildBadge } from '@/lib/buildStatus';
import { badgeLive, badgeTone } from '@/lib/buildStatus';

const props = defineProps<{
    badge: BuildBadge;
}>();

const { t } = useI18n();

const label = computed(() => t(`build.badge.${props.badge.state}`));
</script>

<template>
    <span
        class="inline-flex h-5 shrink-0 items-center gap-1 rounded-full border px-1.5 text-[10px] font-medium"
        :class="badgeTone(badge.state)"
        :title="`${label} · ${badge.repository}`"
    >
        <span
            class="size-1.5 rounded-full bg-current"
            :class="{ 'animate-pulse': badgeLive(badge.state) }"
        />
        {{ label }}
    </span>
</template>
