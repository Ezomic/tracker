<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Bot } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/projects/agent-runs';

const props = defineProps<{
    projectKey: string;
    repository: string;
    startable: number;
}>();

const open = ref(false);
const starting = ref(false);

function start(): void {
    router.post(
        store({ project: props.projectKey }).url,
        {},
        {
            preserveScroll: true,
            onStart: () => {
                starting.value = true;
            },
            onFinish: () => {
                starting.value = false;
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm" :disabled="startable === 0">
                <Bot class="size-4" />
                {{ $t('agent.startAll', startable) }}
            </Button>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    $t('agent.startAllTitle', startable)
                }}</DialogTitle>
                <DialogDescription>
                    {{ $t('agent.startAllBody', { repository }) }}
                </DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <DialogClose as-child>
                    <Button variant="ghost">{{ $t('common.cancel') }}</Button>
                </DialogClose>
                <Button :disabled="starting" @click="start">
                    <Spinner v-if="starting" />
                    {{ $t('agent.confirm') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
