<script setup lang="ts">
import { WandSparkles } from '@lucide/vue';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MarkdownContent from '@/components/MarkdownContent.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { requestImprovement } from '@/lib/issueImprove';
import { improve } from '@/routes/issues';

const props = defineProps<{
    identifier: string;
    description: string;
    emphasised: boolean;
}>();

const emit = defineEmits<{ accept: [description: string] }>();

const { t } = useI18n();
const open = ref(false);
const loading = ref(false);
const proposal = ref('');
const error = ref<string | null>(null);

async function ask(): Promise<void> {
    loading.value = true;
    error.value = null;

    const result = await requestImprovement(
        improve({ issue: props.identifier }).url,
    );

    loading.value = false;

    if ('description' in result) {
        proposal.value = result.description;
        open.value = true;

        return;
    }

    error.value = result.error ?? t('improve.failed');
}

function accept(): void {
    emit('accept', proposal.value);
    open.value = false;
}
</script>

<template>
    <div class="grid gap-1">
        <Button
            size="sm"
            :variant="emphasised ? 'default' : 'ghost'"
            class="justify-self-start"
            :disabled="loading"
            @click="ask"
        >
            <Spinner v-if="loading" />
            <WandSparkles v-else class="size-3.5" />
            {{ $t('improve.button') }}
        </Button>
        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

        <Dialog v-model:open="open">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{{ $t('improve.title') }}</DialogTitle>
                    <DialogDescription>
                        {{ $t('improve.description') }}
                    </DialogDescription>
                </DialogHeader>
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="grid content-start gap-2">
                        <p class="text-xs font-medium text-muted-foreground">
                            {{ $t('improve.current') }}
                        </p>
                        <div
                            class="rounded-md border border-border p-3 text-sm"
                        >
                            <MarkdownContent
                                v-if="description.trim() !== ''"
                                :source="description"
                            />
                            <p v-else class="text-muted-foreground">
                                {{ $t('improve.empty') }}
                            </p>
                        </div>
                    </div>
                    <div class="grid content-start gap-2">
                        <p class="text-xs font-medium text-muted-foreground">
                            {{ $t('improve.proposal') }}
                        </p>
                        <div
                            class="rounded-md border border-primary/40 p-3 text-sm"
                        >
                            <MarkdownContent :source="proposal" />
                        </div>
                    </div>
                </div>
                <DialogFooter>
                    <DialogClose as-child>
                        <Button variant="ghost">{{
                            $t('common.cancel')
                        }}</Button>
                    </DialogClose>
                    <Button @click="accept">{{ $t('improve.accept') }}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
