<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Link2 } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/issues/links';

const props = defineProps<{
    identifier: string;
    /** Tickets the check says this one waits on, open and not linked yet. */
    suggestions: { identifier: string; title: string }[];
    /** The viewer may edit the ticket, so may link it. */
    canLink: boolean;
}>();

const linking = ref<string | null>(null);

/** Link only on the owner's click: the check itself never links anything. */
function link(blocker: string): void {
    router.post(
        store({ issue: props.identifier }).url,
        { relation: 'blocked_by', issue: blocker },
        {
            preserveScroll: true,
            onStart: () => {
                linking.value = blocker;
            },
            onFinish: () => {
                linking.value = null;
            },
        },
    );
}
</script>

<template>
    <div
        v-if="suggestions.length > 0"
        class="grid gap-1 rounded-md bg-muted/50 px-2 py-1.5"
    >
        <p class="text-xs font-medium text-muted-foreground">
            {{ $t('readiness.dependsOn') }}
        </p>
        <p v-if="canLink" class="text-xs text-muted-foreground">
            {{ $t('readiness.dependsOnHelp') }}
        </p>
        <ul class="grid gap-1 text-sm">
            <li
                v-for="suggestion in suggestions"
                :key="suggestion.identifier"
                class="flex items-center justify-between gap-2"
            >
                <span class="min-w-0 truncate">
                    <span class="font-mono text-xs text-muted-foreground">
                        {{ suggestion.identifier }}
                    </span>
                    {{ suggestion.title }}
                </span>
                <Button
                    v-if="canLink"
                    size="sm"
                    variant="ghost"
                    class="h-6 shrink-0 px-1.5 text-xs"
                    :disabled="linking !== null"
                    @click="link(suggestion.identifier)"
                >
                    <Spinner v-if="linking === suggestion.identifier" />
                    <Link2 v-else class="size-3" />
                    {{ $t('readiness.linkBlocker') }}
                </Button>
            </li>
        </ul>
    </div>
</template>
