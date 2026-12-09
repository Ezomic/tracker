<script setup lang="ts">
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3';
import { ArrowLeft, RefreshCw } from '@lucide/vue';
import { watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { index as projectsIndex } from '@/routes/projects';
import { run, update } from '@/routes/projects/azure-sync';
import type { AzureBoard, AzureSyncRun, AzureSyncSettings } from '@/types';

const props = defineProps<{
    project: { key: string; name: string };
    settings: AzureSyncSettings;
    tokenSet: boolean;
    availableBoards: AzureBoard[];
    boardsError: string | null;
    pending: boolean;
    lastRun: AzureSyncRun | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Projects', href: projectsIndex() }],
    },
});

const form = useForm({ ...props.settings, token: '' });
const runForm = useForm({ sync: '' });

function toggleBoard(team: string, checked: boolean) {
    form.boards = checked
        ? [...form.boards, team]
        : form.boards.filter((board) => board !== team);

    if (form.default_board && !form.boards.includes(form.default_board)) {
        form.default_board = form.boards[0] ?? null;
    }

    if (!form.default_board) {
        form.default_board = form.boards[0] ?? null;
    }
}

function save() {
    form.put(update.url(props.project.key), {
        preserveScroll: true,
        onSuccess: () => form.reset('token'),
    });
}

function syncNow() {
    runForm.post(run.url(props.project.key), { preserveScroll: true });
}

const poll = usePoll(
    3000,
    { only: ['pending', 'lastRun'] },
    { autoStart: false },
);

watch(
    () => props.pending,
    (pending) => (pending ? poll.start() : poll.stop()),
    { immediate: true },
);

function when(iso: string): string {
    return new Date(iso).toLocaleString();
}
</script>

<template>
    <Head :title="$t('azureSync.headTitle', { project: project.name })" />

    <div class="px-4 py-6">
        <Link
            :href="projectsIndex()"
            class="mb-4 flex w-fit items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        >
            <ArrowLeft class="size-4" />
            {{ $t('azureSync.backToProjects') }}
        </Link>

        <Heading
            :title="$t('azureSync.title')"
            :description="
                $t('azureSync.description', { project: project.name })
            "
        />

        <div class="max-w-2xl space-y-6">
            <form class="space-y-4" @submit.prevent="save">
                <div class="flex items-center gap-3">
                    <Switch id="azure-sync-enabled" v-model="form.enabled" />
                    <Label for="azure-sync-enabled">
                        {{ $t('azureSync.enabled') }}
                    </Label>
                </div>
                <InputError :message="form.errors.enabled" />

                <template v-if="form.enabled">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="azure-sync-organization">
                                {{ $t('azureSync.organization') }}
                            </Label>
                            <Input
                                id="azure-sync-organization"
                                v-model="form.organization"
                                maxlength="64"
                                placeholder="personablenl"
                            />
                            <InputError :message="form.errors.organization" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="azure-sync-project">
                                {{ $t('azureSync.azureProject') }}
                            </Label>
                            <Input
                                id="azure-sync-project"
                                v-model="form.azure_project"
                                maxlength="64"
                            />
                            <InputError :message="form.errors.azure_project" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="azure-sync-token">
                            {{ $t('azureSync.token') }}
                        </Label>
                        <Input
                            id="azure-sync-token"
                            v-model="form.token"
                            type="password"
                            autocomplete="off"
                            maxlength="512"
                            :placeholder="
                                tokenSet ? $t('azureSync.tokenKept') : ''
                            "
                        />
                        <p class="text-xs text-muted-foreground">
                            {{ $t('azureSync.tokenHint') }}
                        </p>
                        <InputError :message="form.errors.token" />
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="mb-2 text-sm font-medium">
                            {{ $t('azureSync.boards') }}
                        </legend>

                        <p v-if="boardsError" class="text-sm text-destructive">
                            {{ $t(`azureSync.errors.${boardsError}`) }}
                        </p>
                        <p
                            v-else-if="availableBoards.length === 0"
                            class="text-sm text-muted-foreground"
                        >
                            {{ $t('azureSync.boardsAfterSave') }}
                        </p>

                        <div
                            v-for="board in availableBoards"
                            :key="board.team"
                            class="flex items-center gap-2"
                        >
                            <Checkbox
                                :id="`azure-board-${board.team}`"
                                :model-value="form.boards.includes(board.team)"
                                @update:model-value="
                                    (checked) =>
                                        toggleBoard(
                                            board.team,
                                            checked === true,
                                        )
                                "
                            />
                            <Label :for="`azure-board-${board.team}`">
                                {{ board.team }}
                            </Label>
                        </div>
                        <InputError :message="form.errors.boards" />
                    </fieldset>

                    <div v-if="form.boards.length > 1" class="grid gap-2">
                        <Label for="azure-sync-default-board">
                            {{ $t('azureSync.defaultBoard') }}
                        </Label>
                        <Select v-model="form.default_board">
                            <SelectTrigger
                                id="azure-sync-default-board"
                                class="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="board in form.boards"
                                    :key="board"
                                    :value="board"
                                >
                                    {{ board }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p class="text-xs text-muted-foreground">
                            {{ $t('azureSync.defaultBoardHint') }}
                        </p>
                        <InputError :message="form.errors.default_board" />
                    </div>

                    <div class="grid gap-1">
                        <div class="flex items-center gap-3">
                            <Switch
                                id="azure-sync-push"
                                v-model="form.push_enabled"
                            />
                            <Label for="azure-sync-push">
                                {{ $t('azureSync.push') }}
                            </Label>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ $t('azureSync.pushHint') }}
                        </p>
                        <InputError :message="form.errors.push_enabled" />
                    </div>

                    <div v-if="form.push_enabled" class="grid gap-1 pl-12">
                        <div class="flex items-center gap-3">
                            <Switch
                                id="azure-sync-push-status-only"
                                v-model="form.push_status_only"
                            />
                            <Label for="azure-sync-push-status-only">
                                {{ $t('azureSync.pushStatusOnly') }}
                            </Label>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ $t('azureSync.pushStatusOnlyHint') }}
                        </p>
                        <InputError :message="form.errors.push_status_only" />
                    </div>
                </template>

                <Button type="submit" :disabled="form.processing">
                    {{ $t('common.save') }}
                </Button>
            </form>

            <section
                v-if="settings.enabled"
                class="space-y-3 rounded-lg border border-border p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold">
                        {{ $t('azureSync.lastSync') }}
                    </h2>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="pending || runForm.processing"
                        @click="syncNow"
                    >
                        <RefreshCw :class="{ 'animate-spin': pending }" />
                        {{
                            pending
                                ? $t('azureSync.syncing')
                                : $t('azureSync.syncNow')
                        }}
                    </Button>
                </div>
                <InputError :message="runForm.errors.sync" />

                <p v-if="!lastRun" class="text-sm text-muted-foreground">
                    {{ $t('azureSync.never') }}
                </p>

                <template v-else>
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <Badge
                            :variant="
                                lastRun.status === 'failed'
                                    ? 'destructive'
                                    : 'secondary'
                            "
                        >
                            {{ $t(`azureSync.status.${lastRun.status}`) }}
                        </Badge>
                        <span class="text-muted-foreground">
                            {{ when(lastRun.finishedAt) }}
                        </span>
                    </div>

                    <p
                        v-if="lastRun.status !== 'failed'"
                        class="text-sm text-muted-foreground"
                    >
                        {{
                            $t('azureSync.counts', {
                                imported: lastRun.imported,
                                updated: lastRun.updated,
                                archived: lastRun.archived,
                            })
                        }}
                    </p>
                    <p v-else class="text-sm text-muted-foreground">
                        {{
                            lastRun.succeededAt
                                ? $t('azureSync.lastSuccess', {
                                      when: when(lastRun.succeededAt),
                                  })
                                : $t('azureSync.noSuccess')
                        }}
                    </p>

                    <p v-if="lastRun.error" class="text-sm text-destructive">
                        {{ $t(`azureSync.errors.${lastRun.error}`) }}
                    </p>
                </template>

                <p class="text-xs text-muted-foreground">
                    {{ $t('azureSync.readOnly') }}
                </p>
            </section>
        </div>
    </div>
</template>
