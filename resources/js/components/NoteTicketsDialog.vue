<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ListPlus } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MarkdownContent from '@/components/MarkdownContent.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { requestNoteTickets } from '@/lib/noteTickets';
import type { NoteTicketDraft } from '@/lib/noteTickets';
import { draft, store } from '@/routes/projects/notes/tickets';

const props = defineProps<{
    projectKey: string;
    noteId: number;
}>();

interface Row extends NoteTicketDraft {
    keep: boolean;
}

const { t } = useI18n();
const open = ref(false);
const loading = ref(false);
const creating = ref(false);
const error = ref<string | null>(null);
const rows = ref<Row[]>([]);
const kept = computed(() => rows.value.filter((row) => row.keep));

async function ask(): Promise<void> {
    loading.value = true;
    error.value = null;

    const result = await requestNoteTickets(
        draft({ project: props.projectKey, note: props.noteId }).url,
    );

    loading.value = false;

    if ('tickets' in result) {
        rows.value = result.tickets.map((ticket) => ({
            ...ticket,
            keep: ticket.duplicate_of === null,
        }));
        open.value = true;

        return;
    }

    error.value = result.error ?? t('noteTickets.failed');
}

function create(): void {
    router.post(
        store({ project: props.projectKey, note: props.noteId }).url,
        {
            tickets: kept.value.map((row) => ({
                title: row.title,
                description: row.description,
                type: row.type,
                priority: row.priority,
                parent_id: row.parent_id,
            })),
        },
        {
            preserveScroll: true,
            onStart: () => {
                creating.value = true;
            },
            onFinish: () => {
                creating.value = false;
            },
            onSuccess: () => {
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <Button size="sm" variant="outline" :disabled="loading" @click="ask">
        <Spinner v-if="loading" />
        <ListPlus v-else />
        {{ $t('noteTickets.button') }}
    </Button>
    <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ $t('noteTickets.title') }}</DialogTitle>
                <DialogDescription>
                    {{ $t('noteTickets.description') }}
                </DialogDescription>
            </DialogHeader>

            <p v-if="rows.length === 0" class="text-sm text-muted-foreground">
                {{ $t('noteTickets.none') }}
            </p>

            <ul class="grid gap-3">
                <li
                    v-for="(row, index) in rows"
                    :key="index"
                    class="grid gap-2 rounded-md border border-border p-3"
                    :class="{ 'opacity-60': !row.keep }"
                >
                    <div class="flex items-center gap-2">
                        <Checkbox
                            v-model="row.keep"
                            :aria-label="$t('noteTickets.keep')"
                        />
                        <Input v-model="row.title" class="h-8" />
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5 pl-6">
                        <Badge variant="outline">{{
                            $t(`issueType.${row.type}`)
                        }}</Badge>
                        <Badge v-if="row.priority !== 'none'" variant="outline">
                            {{ $t(`priority.${row.priority}`) }}
                        </Badge>
                        <Badge v-if="row.epic" variant="secondary">
                            {{ $t('noteTickets.epic', { epic: row.epic }) }}
                        </Badge>
                        <span
                            v-if="row.duplicate_of"
                            class="text-xs text-amber-700 dark:text-amber-400"
                        >
                            {{
                                $t('noteTickets.duplicate', {
                                    identifier: row.duplicate_of,
                                })
                            }}
                        </span>
                    </div>
                    <details v-if="row.description" class="pl-6 text-sm">
                        <summary
                            class="cursor-pointer text-xs text-muted-foreground"
                        >
                            {{ $t('noteTickets.showDescription') }}
                        </summary>
                        <MarkdownContent
                            class="mt-2"
                            :source="row.description"
                        />
                    </details>
                </li>
            </ul>

            <DialogFooter>
                <DialogClose as-child>
                    <Button variant="ghost">{{ $t('common.cancel') }}</Button>
                </DialogClose>
                <Button
                    :disabled="kept.length === 0 || creating"
                    @click="create"
                >
                    <Spinner v-if="creating" />
                    {{ $t('noteTickets.create', kept.length) }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
