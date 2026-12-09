<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Bot } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import type { Blocker } from '@/lib/agentContext';
import {
    createContextDraft,
    gainMessage,
    requestAgentContext,
} from '@/lib/agentContext';
import { show } from '@/routes/issues';
import { context as contextRoute, store } from '@/routes/issues/agent';
import type { IssueReadiness } from '@/types';

const props = defineProps<{
    identifier: string;
    repository: string;
    repositories: string[];
    readiness: IssueReadiness | null;
    canDraft?: boolean;
    blockers?: Blocker[];
    /** A dev agent ran on this ticket before, so a clean run is offered. */
    earlierRuns?: boolean;
    pullRequest?: string | null;
}>();

const page = usePage();
const error = computed(() => page.props.errors?.agent);
const contextError = computed(() => page.props.errors?.context);
const open = ref(false);
const starting = ref(false);
const chosen = ref(props.repository);
/** Start over on a new branch, without what earlier runs left on the ticket. */
const clean = ref(false);
const {
    text: context,
    drafting,
    failed: draftFailed,
    message: draftMessage,
    gain,
    edited,
    draft,
    stop: stopDrafting,
    clear: clearContext,
} = createContextDraft((repository, isClean) =>
    requestAgentContext(
        contextRoute({ issue: props.identifier }).url,
        repository,
        undefined,
        isClean,
    ),
);

function draftIfAllowed(): void {
    if (props.canDraft && open.value) {
        void draft(chosen.value, clean.value);
    }
}

watch(open, (isOpen) => (isOpen ? draftIfAllowed() : stopDrafting()));
watch(chosen, draftIfAllowed);
watch(clean, draftIfAllowed);
// A newer check changes what the draft and its scores rest on: an untouched
// draft goes, so the next open drafts against the new check.
watch(
    () => props.readiness?.checkedAt,
    () => {
        if (!edited.value) {
            clearContext();
        }
    },
);

const warning = computed(() => {
    if (!props.readiness) {
        return 'agent.notChecked';
    }

    if (!props.readiness.ready && !props.readiness.canStart) {
        return 'agent.notReady';
    }

    return props.readiness.stale ? 'agent.stale' : null;
});

function start(): void {
    stopDrafting();
    router.post(
        store({ issue: props.identifier }).url,
        {
            repository: chosen.value,
            context: context.value,
            clean: clean.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                clearContext();
                clean.value = false;
            },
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
                        {{ $t('agent.confirmBody', { repository: chosen }) }}
                    </DialogDescription>
                </DialogHeader>
                <div v-if="repositories.length > 1" class="grid gap-2">
                    <Label :for="`agent-repository-${identifier}`">{{
                        $t('agent.repository')
                    }}</Label>
                    <Select v-model="chosen">
                        <SelectTrigger
                            :id="`agent-repository-${identifier}`"
                            class="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="repo in repositories"
                                :key="repo"
                                :value="repo"
                            >
                                {{ repo }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
                <fieldset
                    v-if="earlierRuns"
                    class="grid gap-2"
                    data-test="agent-run-kind"
                >
                    <legend class="mb-2 text-sm font-medium">
                        {{ $t('agent.runKind') }}
                    </legend>
                    <label
                        v-for="option in [false, true]"
                        :key="String(option)"
                        class="flex cursor-pointer gap-2 rounded-md border px-3 py-2 text-sm has-[:checked]:border-primary"
                    >
                        <input
                            v-model="clean"
                            type="radio"
                            :name="`agent-run-kind-${identifier}`"
                            :value="option"
                            class="mt-0.5"
                        />
                        <span class="grid gap-0.5">
                            <span class="font-medium">{{
                                $t(option ? 'agent.clean' : 'agent.continue')
                            }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                option
                                    ? $t(
                                          pullRequest
                                              ? 'agent.cleanHintPr'
                                              : 'agent.cleanHint',
                                      )
                                    : $t('agent.continueHint')
                            }}</span>
                        </span>
                    </label>
                </fieldset>
                <div class="grid gap-2">
                    <Label :for="`agent-context-${identifier}`">{{
                        $t('agent.context')
                    }}</Label>
                    <textarea
                        :id="`agent-context-${identifier}`"
                        v-model="context"
                        name="context"
                        rows="4"
                        maxlength="5000"
                        :placeholder="$t('agent.contextPlaceholder')"
                        class="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                    />
                    <p
                        v-if="drafting"
                        class="flex items-center gap-2 text-xs text-muted-foreground"
                    >
                        <Spinner class="size-3" />
                        {{ $t('agent.drafting') }}
                    </p>
                    <p
                        v-else-if="gain"
                        class="text-xs text-muted-foreground"
                        data-test="readiness-gain"
                    >
                        <span class="font-medium text-foreground">{{
                            $t(gainMessage(gain).key, gainMessage(gain).params)
                        }}</span>
                        <template v-if="edited">
                            {{ $t('agent.readinessEdited') }}</template
                        >
                    </p>
                    <p v-else-if="draftFailed" class="text-xs text-destructive">
                        {{ draftMessage ?? $t('agent.draftFailed') }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ $t('agent.contextHint') }}
                    </p>
                </div>
                <div
                    v-if="blockers && blockers.length > 0"
                    class="grid gap-1 rounded-md border border-amber-500/40 px-3 py-2 text-sm text-amber-700 dark:text-amber-400"
                    data-test="agent-blockers"
                >
                    <p class="font-medium">
                        {{ $t('agent.blockedBy', blockers.length) }}
                    </p>
                    <ul class="grid gap-0.5">
                        <li
                            v-for="blocker in blockers"
                            :key="blocker.identifier"
                        >
                            <Link
                                :href="show({ issue: blocker.identifier })"
                                class="hover:underline"
                            >
                                {{ blocker.identifier }} — {{ blocker.title }}
                            </Link>
                            ({{ $t(`status.${blocker.status}`) }})
                        </li>
                    </ul>
                    <p class="text-xs">{{ $t('agent.blockedByHint') }}</p>
                </div>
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
                    <Button :disabled="starting || drafting" @click="start">
                        <Spinner v-if="starting" />
                        {{ $t('agent.confirm') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
        <p v-if="contextError" class="text-sm text-destructive">
            {{ contextError }}
        </p>
    </section>
</template>
