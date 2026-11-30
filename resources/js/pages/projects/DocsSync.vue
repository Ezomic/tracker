<script setup lang="ts">
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3';
import { ArrowLeft, RefreshCw } from '@lucide/vue';
import { computed, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { run, update } from '@/routes/projects/docs-sync';
import { index as notesIndex } from '@/routes/projects/notes';
import type { DocsSyncRun, DocsSyncSettings } from '@/types';

const props = defineProps<{
    project: { key: string; name: string };
    configured: boolean;
    trusted: boolean;
    repositories: string[];
    settings: DocsSyncSettings;
    pending: boolean;
    lastRun: DocsSyncRun | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Projects', href: projectsIndex() }],
    },
});

const form = useForm({ ...props.settings });
const unlinked = computed(
    () =>
        props.settings.repository !== '' &&
        !props.repositories.includes(props.settings.repository),
);
const runForm = useForm({ sync: '' });

function save() {
    form.put(update.url(props.project.key), {
        preserveScroll: true,
        // Show the folder as it was stored, with its trailing slash.
        onSuccess: () => (form.folder = props.settings.folder),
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
    <Head :title="$t('docsSync.headTitle', { project: project.name })" />

    <div class="px-4 py-6">
        <Link
            :href="notesIndex(project.key)"
            class="mb-4 flex w-fit items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
        >
            <ArrowLeft class="size-4" />
            {{ $t('notes.backToNotes') }}
        </Link>

        <Heading
            :title="$t('docsSync.title')"
            :description="$t('docsSync.description', { project: project.name })"
        />

        <div class="max-w-2xl space-y-6">
            <Alert v-if="!trusted">
                <AlertDescription>
                    {{ $t('docsSync.notTrusted') }}
                </AlertDescription>
            </Alert>

            <Alert v-if="!configured">
                <AlertDescription>
                    {{ $t('docsSync.notConfigured') }}
                </AlertDescription>
            </Alert>

            <form class="space-y-4" @submit.prevent="save">
                <div class="flex items-center gap-3">
                    <Switch
                        id="docs-sync-enabled"
                        v-model="form.enabled"
                        :disabled="!trusted && !settings.enabled"
                    />
                    <Label for="docs-sync-enabled">
                        {{ $t('docsSync.enabled') }}
                    </Label>
                </div>
                <InputError :message="form.errors.enabled" />

                <Alert v-if="unlinked" variant="destructive">
                    <AlertDescription>
                        {{
                            $t('docsSync.unlinked', {
                                repository: settings.repository,
                            })
                        }}
                    </AlertDescription>
                </Alert>

                <p
                    v-if="repositories.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('docsSync.noRepository') }}
                </p>

                <template v-else-if="form.enabled">
                    <div class="grid gap-2">
                        <Label for="docs-sync-repository">
                            {{ $t('docsSync.repository') }}
                        </Label>
                        <Select v-model="form.repository">
                            <SelectTrigger
                                id="docs-sync-repository"
                                class="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-if="unlinked"
                                    :value="settings.repository"
                                    disabled
                                >
                                    {{ settings.repository }}
                                </SelectItem>
                                <SelectItem
                                    v-for="repository in repositories"
                                    :key="repository"
                                    :value="repository"
                                >
                                    {{ repository }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="form.errors.repository" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="docs-sync-folder">
                            {{ $t('docsSync.folder') }}
                        </Label>
                        <Input
                            id="docs-sync-folder"
                            v-model="form.folder"
                            maxlength="200"
                        />
                        <p class="text-xs text-muted-foreground">
                            {{ $t('docsSync.folderHint') }}
                        </p>
                        <InputError :message="form.errors.folder" />
                    </div>
                </template>

                <p
                    v-if="settings.enabled && !form.enabled"
                    class="text-sm text-destructive"
                >
                    {{ $t('docsSync.disableWarning') }}
                </p>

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
                        {{ $t('docsSync.lastSync') }}
                    </h2>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="
                            !trusted ||
                            !configured ||
                            pending ||
                            runForm.processing
                        "
                        @click="syncNow"
                    >
                        <RefreshCw :class="{ 'animate-spin': pending }" />
                        {{
                            pending
                                ? $t('docsSync.syncing')
                                : $t('docsSync.syncNow')
                        }}
                    </Button>
                </div>
                <InputError :message="runForm.errors.sync" />

                <p v-if="!lastRun" class="text-sm text-muted-foreground">
                    {{ $t('docsSync.never') }}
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
                            {{ $t(`docsSync.status.${lastRun.status}`) }}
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
                            $t('docsSync.counts', {
                                imported: lastRun.imported,
                                updated: lastRun.updated,
                                archived: lastRun.archived,
                            })
                        }}
                    </p>
                    <p v-else class="text-sm text-muted-foreground">
                        {{
                            lastRun.succeededAt
                                ? $t('docsSync.lastSuccess', {
                                      when: when(lastRun.succeededAt),
                                  })
                                : $t('docsSync.noSuccess')
                        }}
                    </p>

                    <p v-if="lastRun.error" class="text-sm text-destructive">
                        {{ $t(`docsSync.errors.${lastRun.error}`) }}
                    </p>

                    <div v-if="lastRun.skipped.length" class="space-y-1">
                        <p class="text-sm font-medium">
                            {{ $t('docsSync.skippedTitle') }}
                        </p>
                        <ul class="space-y-1 text-sm">
                            <li
                                v-for="file in lastRun.skipped"
                                :key="file.path"
                                class="flex flex-wrap items-baseline gap-x-2"
                            >
                                <code class="font-mono text-xs break-all">{{
                                    file.path
                                }}</code>
                                <span class="text-muted-foreground">
                                    {{ $t(`docsSync.skipped.${file.reason}`) }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </template>
            </section>
        </div>
    </div>
</template>
