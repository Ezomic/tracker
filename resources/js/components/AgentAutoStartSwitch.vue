<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { update } from '@/routes/projects/agent-auto-start';

const props = defineProps<{
    projectKey: string;
    enabled: boolean;
    maxRunning: number;
    autoMerge: boolean;
}>();

function save(
    enabled: boolean,
    maxRunning: number,
    autoMerge: boolean = props.autoMerge,
): void {
    router.put(
        update({ project: props.projectKey }).url,
        { enabled, max_running: maxRunning, auto_merge: autoMerge },
        { preserveScroll: true, preserveState: true },
    );
}
</script>

<template>
    <Label
        class="flex items-center gap-2 text-sm font-normal text-muted-foreground"
        :title="$t('board.autoStartHelp')"
        data-test="agent-auto-start"
    >
        <Switch
            :model-value="enabled"
            @update:model-value="(value: boolean) => save(value, maxRunning)"
        />
        {{ $t('board.autoStart') }}
        <select
            v-if="enabled"
            :value="maxRunning"
            :aria-label="$t('board.autoStartMax')"
            class="h-7 rounded-md border border-input bg-transparent px-1.5 text-xs"
            @change="
                (event) =>
                    save(
                        true,
                        Number((event.target as HTMLSelectElement).value),
                    )
            "
        >
            <option v-for="count in 5" :key="count" :value="count">
                {{ $t('board.autoStartAtOnce', { count }) }}
            </option>
        </select>
    </Label>
    <Label
        class="flex items-center gap-2 text-sm font-normal text-muted-foreground"
        :title="$t('board.autoMergeHelp')"
        data-test="agent-auto-merge"
    >
        <Switch
            :model-value="autoMerge"
            @update:model-value="
                (value: boolean) => save(enabled, maxRunning, value)
            "
        />
        {{ $t('board.autoMerge') }}
    </Label>
</template>
