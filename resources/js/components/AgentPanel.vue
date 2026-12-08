<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Bot } from '@lucide/vue';
import { computed, ref } from 'vue';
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
import { store } from '@/routes/issues/agent';
import type { IssueReadiness } from '@/types';

const props = defineProps<{
    identifier: string;
    repository: string;
    readiness: IssueReadiness | null;
}>();

const page = usePage();
const error = computed(() => page.props.errors?.agent);
const open = ref(false);
const starting = ref(false);

const warning = computed(() => {
    if (!props.readiness) {
        return 'agent.notChecked';
    }

    if (!props.readiness.ready) {
        return 'agent.notReady';
    }

    return props.readiness.stale ? 'agent.stale' : null;
});

function start(): void {
    router.post(
        store({ issue: props.identifier }).url,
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
    <section class="grid gap-2">
        <Dialog v-model:open="open">
            <DialogTrigger as-child>
                <Button variant="outline" size="sm" class="justify-start">
                    <Bot class="size-4" />
                    {{ $t('agent.start') }}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('agent.confirmTitle') }}</DialogTitle>
                    <DialogDescription>
                        {{ $t('agent.confirmBody', { repository }) }}
                    </DialogDescription>
                </DialogHeader>
                <p
                    v-if="warning"
                    class="rounded-md border border-amber-500/40 px-3 py-2 text-sm text-amber-700 dark:text-amber-400"
                >
                    {{ $t(warning) }}
                </p>
                <DialogFooter>
                    <DialogClose as-child>
                        <Button variant="ghost">{{
                            $t('common.cancel')
                        }}</Button>
                    </DialogClose>
                    <Button :disabled="starting" @click="start">
                        <Spinner v-if="starting" />
                        {{ $t('agent.confirm') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
    </section>
</template>
