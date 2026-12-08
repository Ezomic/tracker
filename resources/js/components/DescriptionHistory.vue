<script setup lang="ts">
import { History } from '@lucide/vue';
import { computed, ref } from 'vue';
import MarkdownContent from '@/components/MarkdownContent.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import type { DescriptionRevision } from '@/types';

const props = defineProps<{
    revisions: DescriptionRevision[];
    canRestore: boolean;
}>();

const emit = defineEmits<{ restore: [description: string] }>();

const open = ref(false);
const selectedId = ref<number | null>(null);
const selected = computed(
    () =>
        props.revisions.find((revision) => revision.id === selectedId.value) ??
        props.revisions[0] ??
        null,
);

function when(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function restore(): void {
    if (selected.value) {
        emit('restore', selected.value.description);
        open.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="ghost"
                size="sm"
                class="h-6 px-1.5 text-xs text-muted-foreground"
            >
                <History class="size-3.5" />
                {{
                    $t('descriptionHistory.button', { count: revisions.length })
                }}
            </Button>
        </DialogTrigger>
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
            <DialogHeader>
                <DialogTitle>{{ $t('descriptionHistory.title') }}</DialogTitle>
                <DialogDescription>
                    {{ $t('descriptionHistory.description') }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-4 md:grid-cols-[14rem_1fr]">
                <ul class="grid content-start gap-1">
                    <li v-for="revision in revisions" :key="revision.id">
                        <button
                            type="button"
                            class="w-full rounded-md px-2 py-1.5 text-left text-sm hover:bg-accent"
                            :class="{
                                'bg-accent': selected?.id === revision.id,
                            }"
                            @click="selectedId = revision.id"
                        >
                            <span class="block">{{
                                when(revision.createdAt)
                            }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{
                                    revision.reason
                                        ? $t(
                                              `descriptionHistory.reasons.${revision.reason}`,
                                          )
                                        : (revision.user ??
                                          $t('descriptionHistory.system'))
                                }}
                            </span>
                        </button>
                    </li>
                </ul>
                <div v-if="selected" class="grid content-start gap-3">
                    <div class="rounded-md border border-border p-3 text-sm">
                        <MarkdownContent
                            v-if="selected.description.trim() !== ''"
                            :source="selected.description"
                        />
                        <p v-else class="text-muted-foreground">
                            {{ $t('improve.empty') }}
                        </p>
                    </div>
                    <Button
                        v-if="canRestore"
                        class="justify-self-end"
                        @click="restore"
                    >
                        {{ $t('descriptionHistory.restore') }}
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
