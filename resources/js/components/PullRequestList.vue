<script setup lang="ts">
import { GitPullRequest } from '@lucide/vue';
import { computed } from 'vue';
import type { PullRequestSummary } from '@/lib/pullRequests';
import {
    pullRequestLabel,
    pullRequestsToShow,
    pullRequestTone,
} from '@/lib/pullRequests';

const props = defineProps<{
    pullRequests?: PullRequestSummary[] | null;
    legacyUrl: string | null;
}>();

const shown = computed(() =>
    pullRequestsToShow(props.pullRequests, props.legacyUrl),
);
</script>

<template>
    <a
        v-for="pullRequest in shown"
        :key="pullRequest.url"
        :href="pullRequest.url"
        :title="pullRequest.title ?? undefined"
        target="_blank"
        rel="noopener noreferrer"
        class="inline-flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        data-test="pull-request"
    >
        <GitPullRequest class="size-4 shrink-0" />
        <span class="truncate">
            {{ pullRequestLabel(pullRequest) || $t('issue.pullRequest') }}
        </span>
        <span
            v-if="pullRequest.state"
            class="shrink-0 rounded-full border px-1.5 py-px text-[11px] leading-4 font-medium"
            :class="pullRequestTone[pullRequest.state]"
            :data-pull-request-state="pullRequest.state"
        >
            {{ $t(`issue.pullRequestState.${pullRequest.state}`) }}
        </span>
    </a>
</template>
