<script setup lang="ts">
import { GitPullRequest, Link2, Sparkles, Undo2, Wrench } from '@lucide/vue';
import { useI18n } from 'vue-i18n';
import MarkdownContent from '@/components/MarkdownContent.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { ChatEvent, ChatItem } from '@/types';

defineProps<{
    item: ChatItem;
    /** May undo a change Claude made. */
    canUndo: boolean;
    /** Something else is being sent: wait. */
    busy: boolean;
    /** This entry's change is being undone. */
    undoing: boolean;
}>();

defineEmits<{ undo: [messageId: number] }>();

const { t } = useI18n();

function time(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function eventText(event: ChatEvent): string {
    const data = event.data ?? {};
    const repository =
        typeof data.repository === 'string'
            ? data.repository.slice(data.repository.lastIndexOf('/') + 1)
            : '';

    switch (event.type) {
        case 'agent_started':
            return repository
                ? t('chat.events.startedIn', { repository })
                : t('chat.events.started');
        case 'agent_finished':
            return data.conclusion === 'success'
                ? t('chat.events.finished')
                : t('chat.events.failed');
        case 'pr_opened':
            return t('chat.events.prOpened', {
                number: String(data.number ?? ''),
            });
        case 'pr_merged':
            return t('chat.events.prMerged', {
                number: String(data.number ?? ''),
            });
        default:
            return t('chat.events.linked', { issue: String(data.issue ?? '') });
    }
}

function changedText(parts: string[]): string {
    return parts
        .map((part) => t(`chat.parts.${part}`))
        .join(` ${t('agent.and')} `);
}
</script>

<template>
    <p
        v-if="item.kind === 'event'"
        class="flex items-center justify-center gap-1.5 text-center text-xs text-muted-foreground"
    >
        <GitPullRequest v-if="item.type.startsWith('pr_')" class="size-3" />
        <Link2 v-else-if="item.type === 'linked'" class="size-3" />
        <Wrench v-else class="size-3" />
        {{ eventText(item) }} · {{ time(item.createdAt) }}
    </p>
    <div
        v-else-if="item.role === 'person'"
        class="ml-auto grid max-w-[85%] gap-0.5"
    >
        <p class="text-right text-xs text-muted-foreground">
            {{ item.author ?? $t('chat.formerMember') }} ·
            {{ time(item.createdAt) }}
        </p>
        <p class="rounded-lg bg-muted px-3 py-2 text-sm whitespace-pre-wrap">
            {{ item.body }}
        </p>
    </div>
    <div v-else class="flex max-w-[92%] gap-2">
        <span
            class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-sky-500/10 text-sky-700 dark:text-sky-300"
        >
            <Sparkles class="size-3.5" />
        </span>
        <div class="grid min-w-0 gap-1 text-sm">
            <MarkdownContent :source="item.body" />
            <p
                v-if="item.changed.length > 0"
                class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
            >
                {{
                    $t(item.undone ? 'chat.undone' : 'chat.changed', {
                        parts: changedText(item.changed),
                    })
                }}
                <Button
                    v-if="!item.undone && canUndo"
                    size="sm"
                    variant="ghost"
                    class="h-6 px-1.5 text-xs"
                    :disabled="busy"
                    @click="$emit('undo', item.messageId)"
                >
                    <Spinner v-if="undoing" />
                    <Undo2 v-else class="size-3" />
                    {{ $t('chat.undo') }}
                </Button>
            </p>
        </div>
    </div>
</template>
