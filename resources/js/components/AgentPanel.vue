<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Bot,
    Circle,
    CircleCheck,
    CircleDot,
    CirclePlay,
    GitPullRequest,
} from '@lucide/vue';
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
import { planSteps, waitsOn } from '@/lib/agentPlan';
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
    /** A run is building the ticket now, so no second one starts. */
    busy?: boolean;
}>();

const page = usePage();
const error = computed(() => page.props.errors?.agent);
const contextError = computed(() => page.props.errors?.context);
const open = ref(false);
const starting = ref(false);
const chosen = ref(props.repository);
// The readiness check's repositories and where each is: the ones that wait
// on nothing start side by side, the rest once those they need are built.
const steps = computed(() => planSteps(props.readiness?.repositorySteps ?? []));
// Picking another repository is an override of the plan, so it stays out of
// sight unless asked for; without a plan the picker shows as before.
const overriding = ref(false);
const picking = computed(
    () =>
        props.repositories.length > 1 &&
        (steps.value === null || overriding.value),
);

function override(): void {
    overriding.value = true;
}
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
} = createContextDraft((repository) =>
    requestAgentContext(
        contextRoute({ issue: props.identifier }).url,
        repository,
    ),
);

function draftIfAllowed(): void {
    if (props.canDraft && open.value) {
        void draft(chosen.value);
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        draftIfAllowed();

        return;
    }

    stopDrafting();
    overriding.value = false;
    chosen.value = props.repository;
});
watch(chosen, draftIfAllowed);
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
            // No repository follows the plan: every one that can start now.
            repository: steps.value && !overriding.value ? '' : chosen.value,
            context: context.value,
        },
        {
            preserveScroll: true,
            onSuccess: clearContext,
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
                <Button
                    variant="outline"
                    size="sm"
                    class="justify-start"
                    :disabled="busy"
                    :title="busy ? $t('agent.busy') : undefined"
                    data-test="agent-start"
                    :aria-describedby="busy ? 'agent-busy' : undefined"
                >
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
                <div
                    v-if="steps && !overriding"
                    class="grid gap-2"
                    data-test="agent-plan"
                >
                    <Label>{{ $t('agent.plan') }}</Label>
                    <ol class="grid gap-1.5 text-sm">
                        <li
                            v-for="step in steps"
                            :key="step.repository"
                            class="flex items-start gap-2"
                            :data-plan-state="step.state"
                        >
                            <CircleCheck
                                v-if="step.state === 'merged'"
                                class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                            />
                            <GitPullRequest
                                v-else-if="step.state === 'built'"
                                class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                            />
                            <CircleDot
                                v-else-if="step.state === 'building'"
                                class="mt-0.5 size-4 shrink-0 text-primary"
                            />
                            <CirclePlay
                                v-else-if="step.state === 'now'"
                                class="mt-0.5 size-4 shrink-0 text-primary"
                            />
                            <Circle
                                v-else
                                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="grid">
                                <span
                                    :class="
                                        step.state === 'now'
                                            ? 'font-medium'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{ step.repository }}
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    <template v-if="step.state === 'waiting'">{{
                                        $t('agent.planWaiting', {
                                            needs: waitsOn(
                                                step,
                                                $t('agent.and'),
                                            ),
                                        })
                                    }}</template>
                                    <template v-else>{{
                                        $t(`agent.planState.${step.state}`)
                                    }}</template>
                                </span>
                            </span>
                        </li>
                    </ol>
                    <Button
                        v-if="repositories.length > 1"
                        variant="link"
                        size="sm"
                        class="h-auto justify-self-start px-0 text-xs text-muted-foreground"
                        data-test="agent-plan-override"
                        @click="override"
                    >
                        {{ $t('agent.planOverride') }}
                    </Button>
                </div>
                <div v-if="picking" class="grid gap-2">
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
        <p
            v-if="busy"
            id="agent-busy"
            class="text-sm text-muted-foreground"
            data-test="agent-busy"
        >
            {{ $t('agent.busy') }}
        </p>
        <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
        <p v-if="contextError" class="text-sm text-destructive">
            {{ contextError }}
        </p>
    </section>
</template>
