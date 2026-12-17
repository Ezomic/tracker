<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Layers,
    NotebookText,
    PanelRightClose,
    PanelRightOpen,
    Search,
    Server,
} from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import AgentAutoStartSwitch from '@/components/AgentAutoStartSwitch.vue';
import BuildBadge from '@/components/BuildBadge.vue';
import DevProgressBadge from '@/components/DevProgressBadge.vue';
import EpicPanel from '@/components/EpicPanel.vue';
import IssueViewToggle from '@/components/IssueViewToggle.vue';
import LabelBadge from '@/components/LabelBadge.vue';
import NotesPanel from '@/components/NotesPanel.vue';
import PersonAvatar from '@/components/PersonAvatar.vue';
import PriorityBars from '@/components/PriorityBars.vue';
import ProjectLinks from '@/components/ProjectLinks.vue';
import ReadinessBadge from '@/components/ReadinessBadge.vue';
import StartStartableButton from '@/components/StartStartableButton.vue';
import StartStatusChip from '@/components/StartStatusChip.vue';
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
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { useEpicPanelCollapsed } from '@/composables/useEpicPanelCollapsed';
import type { BuildBadge as BuildBadgeType } from '@/lib/buildStatus';
import { pollWhileVisible, requestJson } from '@/lib/buildStatus';
import type { EpicDropTarget, EpicFocus, ParentChange } from '@/lib/epics';
import {
    epicColor,
    epicOnBoard,
    isEpic,
    isOnBoard,
    matchesEpicFocus,
    panelEpics,
    parentAfterDrop,
    summarizeEpics,
} from '@/lib/epics';
import { assigneePerson } from '@/lib/issuePeople';
import { cannotStart, groupStart, startStatus } from '@/lib/startStatus';
import { matchesTicket, ticketFromQuery } from '@/lib/ticketFilter';
import {
    badges as buildBadgesRoute,
    index as buildStatusIndex,
} from '@/routes/build-status';
import {
    board,
    reorder,
    show,
    updateParent,
    updateState,
    updateStatus,
} from '@/routes/issues';
import { update as updateReadinessAuto } from '@/routes/projects/readiness-auto';
import type {
    BoardIssue,
    BoardNote,
    Issue,
    ProjectLinks as ProjectLinksType,
} from '@/types';

interface WorkflowStateColumn {
    id: number;
    name: string;
    color: string;
    category: string;
}

const props = defineProps<{
    issues: BoardIssue[];
    project?: { key: string; name: string; links: ProjectLinksType } | null;
    workflowStates: WorkflowStateColumn[];
    showArchived: boolean;
    olderDone: number;
    azureBoards: string[];
    readinessAuto: {
        enabled: boolean;
        canToggle: boolean;
        paused: boolean;
    } | null;
    notes: BoardNote[];
    agent: {
        repository: string;
        startable: number;
        autoStart: { enabled: boolean; maxRunning: number };
        autoMerge: boolean;
    } | null;
    /** Whether the build status is open to this person: the link and the card badges. */
    buildStatus?: boolean;
}>();

// Each card's latest agent run or ci state, by ticket; asked again every 30
// seconds while the board is visible (the server reads GitHub for everyone).
const buildBadges = ref<Record<string, BuildBadgeType>>({});
let stopBadges: (() => void) | null = null;

async function loadBuildBadges() {
    const answer = await requestJson<{
        badges: Record<string, BuildBadgeType>;
    }>(buildBadgesRoute().url);

    if (answer !== null) {
        buildBadges.value = answer.badges;
    }
}

onMounted(() => {
    if (props.buildStatus) {
        void loadBuildBadges();
        stopBadges = pollWhileVisible(() => void loadBuildBadges(), 30);
    }
});
onUnmounted(() => stopBadges?.());

function toggleReadinessAuto(value: boolean) {
    if (!props.project) {
        return;
    }

    router.put(
        updateReadinessAuto({ project: props.project.key }).url,
        { enabled: value },
        { preserveScroll: true, preserveState: true },
    );
}

const azureBoard = ref('all');
const boardIssues = computed(() =>
    azureBoard.value === 'all'
        ? props.issues
        : props.issues.filter((issue) => issue.azureBoard === azureBoard.value),
);

function showOlderDone() {
    router.reload({
        data: { done: 'all' },
        only: ['issues', 'olderDone'],
    });
}

function toggleArchived(value: boolean) {
    router.reload({
        data: { archived: value ? 1 : 0 },
        only: ['issues', 'showArchived'],
    });
}

const { t } = useI18n();

const heading = computed(() =>
    props.project
        ? `${props.project.key} · ${t('board.title')}`
        : t('board.title'),
);

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Board', href: board() }],
    },
});

interface BoardColumn {
    key: string;
    label: string;
    color: string | null;
    colorClass: string;
    match: (issue: BoardIssue) => boolean;
    done: boolean;
    drop: (issue: BoardIssue, after?: string | null) => void;
}

const RELOAD = {
    preserveScroll: true,
    preserveState: true,
    only: ['issues', 'agent', 'olderDone'],
};

const LEGACY_COLUMNS: { status: Issue['status']; dot: string }[] = [
    { status: 'backlog', dot: 'bg-muted-foreground/50' },
    { status: 'in_progress', dot: 'bg-primary' },
    { status: 'in_review', dot: 'bg-sky-500' },
    { status: 'done', dot: 'bg-emerald-500' },
];

// Lanes come from the project's type; without one we fall back to the four
// legacy statuses so an untyped project still has a working board.
const columns = computed<BoardColumn[]>(() => {
    if (props.workflowStates.length) {
        return props.workflowStates.map((state) => ({
            key: `state-${state.id}`,
            label: state.name,
            color: state.color,
            colorClass: '',
            match: (issue: BoardIssue) => issue.workflowStateId === state.id,
            done: state.category === 'completed',
            drop: (issue: BoardIssue, after: string | null = null) =>
                router.patch(
                    updateState.url({ issue: issue.identifier }),
                    { workflow_state_id: state.id, after },
                    RELOAD,
                ),
        }));
    }

    return LEGACY_COLUMNS.map((column) => ({
        key: column.status,
        label: t(`status.${column.status}`),
        color: null,
        colorClass: column.dot,
        match: (issue: BoardIssue) => issue.status === column.status,
        done: column.status === 'done',
        drop: (issue: BoardIssue, after: string | null = null) =>
            router.patch(
                updateStatus.url({ issue: issue.identifier }),
                { status: column.status, after },
                RELOAD,
            ),
    }));
});

const epics = computed(() => summarizeEpics(boardIssues.value, columns.value));
const showAllEpics = ref(false);
const epicFocus = ref<EpicFocus>(null);
const shownEpics = computed(() =>
    panelEpics(epics.value, showAllEpics.value, epicFocus.value),
);
const epicHover = ref<EpicFocus>(null);
const epicSheetOpen = ref(false);
const notesSheetOpen = ref(false);
const epicPanelCollapsed = useEpicPanelCollapsed(usePage().props.auth.user.id);
const notesPanelCollapsed = useEpicPanelCollapsed(
    usePage().props.auth.user.id,
    'notesPanel',
);

// Epics live in the panel, so the columns only hold the work itself.
// Narrows the lanes to the tickets typed in; the epic panel keeps every epic.
const ticketQuery = ref('');

const cards = computed(() =>
    boardIssues.value.filter(
        (issue) =>
            !isEpic(issue) &&
            matchesEpicFocus(issue, epicFocus.value) &&
            matchesTicket(issue.identifier, ticketQuery.value),
    ),
);

// Enter opens the one card left, or the ticket typed in when its card is not
// on the board (an old Done card past the cap, or an epic).
function openTicket(): void {
    if (ticketQuery.value.trim() === '') {
        return;
    }

    const target =
        cards.value.length === 1
            ? cards.value[0].identifier
            : cards.value.length === 0
              ? ticketFromQuery(ticketQuery.value, props.project?.key)
              : null;

    if (target !== null) {
        router.visit(show({ issue: target }).url);
    }
}

// A filter on an epic that left the board (archived, reassigned) would leave
// no row to clear it with.
watch(epics, (all) => {
    const focus = epicFocus.value;

    if (typeof focus === 'number' && !all.some((e) => e.id === focus)) {
        epicFocus.value = null;
    }
});

function toggleEpicFocus(focus: number | 'none') {
    epicFocus.value = epicFocus.value === focus ? null : focus;
    epicSheetOpen.value = false;
}

function hoverClass(issue: BoardIssue): string {
    if (epicHover.value === null) {
        return '';
    }

    if (!matchesEpicFocus(issue, epicHover.value)) {
        return 'opacity-30';
    }

    return epicHover.value === 'none' ? '' : 'outline-2 outline-offset-1';
}

function hoverStyle(issue: BoardIssue): Record<string, string> {
    const parent = epicOnBoard(issue);

    return typeof epicHover.value === 'number' && parent
        ? { outlineColor: epicColor(parent.id) }
        : {};
}

// The server sends the lanes in order: the backlog leads with what Claude can
// start, as auto-start takes it (App\Support\BacklogOrder).
const issuesByColumn = computed(() => {
    const grouped = new Map<string, BoardIssue[]>();

    columns.value.forEach((column) => {
        grouped.set(column.key, cards.value.filter(column.match));
    });

    return grouped;
});

// Cards with nothing to show would otherwise render an empty footer row.
function hasMeta(issue: BoardIssue): boolean {
    return assigneePerson(issue) !== null || issue.archivedAt !== null;
}

const draggingId = ref<string | null>(null);
const dragOverKey = ref<string | null>(null);

function onDragStart(event: DragEvent, issue: BoardIssue) {
    draggingId.value = issue.identifier;
    event.dataTransfer?.setData('text/plain', issue.identifier);
}

function onDragEnd() {
    draggingId.value = null;
    dragOverKey.value = null;
    dropAfter.value = null;
}

const draggingIssue = computed(
    () => props.issues.find((i) => i.identifier === draggingId.value) ?? null,
);

function sendParent(
    card: BoardIssue,
    change: ParentChange,
    onSuccess: () => void = () => {},
) {
    router.patch(updateParent.url({ issue: card.identifier }), change, {
        ...RELOAD,
        onSuccess,
        onError: (errors) => toast.error(Object.values(errors)[0]),
    });
}

function onEpicDrop(target: EpicDropTarget) {
    const card = draggingIssue.value;
    onDragEnd();

    const move = card ? parentAfterDrop(card, target) : null;

    if (!card || !move) {
        return;
    }

    const message =
        target === 'none'
            ? t('board.removedFromEpic', {
                  issue: card.identifier,
                  epic: epicOnBoard(card)?.title,
              })
            : t('board.addedToEpic', {
                  issue: card.identifier,
                  epic: target.title,
              });

    sendParent(card, move.change, () =>
        toast(message, {
            action: {
                label: t('board.undo'),
                onClick: () => sendParent(card, move.undo),
            },
        }),
    );
}

// The card the pointer is currently over, so a drop lands where it looks like
// it will rather than always at the top of the column.
const dropAfter = ref<string | null>(null);

function onCardDragOver(event: DragEvent, issue: BoardIssue) {
    if (draggingId.value === null || draggingId.value === issue.identifier) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();

    // Past the midpoint means "after this card", before it means "before".
    const box = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const below = event.clientY > box.top + box.height / 2;

    dropAfter.value = below ? issue.identifier : previousIn(issue);
}

function previousIn(issue: BoardIssue): string | null {
    const column = columns.value.find((c) => c.match(issue));
    const cards = column ? (issuesByColumn.value.get(column.key) ?? []) : [];
    const index = cards.findIndex((c) => c.identifier === issue.identifier);

    return index > 0 ? cards[index - 1].identifier : null;
}

function onDrop(event: DragEvent, column: BoardColumn) {
    dragOverKey.value = null;
    const identifier = event.dataTransfer?.getData('text/plain');
    const issue = props.issues.find((i) => i.identifier === identifier);
    const after = dropAfter.value;
    dropAfter.value = null;

    if (!issue) {
        return;
    }

    // Same lane: only the position changed.
    if (column.match(issue)) {
        router.patch(
            reorder.url({ issue: issue.identifier }),
            { after },
            RELOAD,
        );

        return;
    }

    column.drop(issue, after);
}
</script>

<template>
    <Head :title="$t('board.title')" />

    <div class="flex h-full flex-1 flex-col gap-4 p-4">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-lg font-medium tracking-tight">{{ heading }}</h1>
            <IssueViewToggle active="board" :project-key="project?.key" />
            <ProjectLinks v-if="project" :links="project.links" />
            <Select v-if="azureBoards.length > 0" v-model="azureBoard">
                <SelectTrigger class="h-8 w-auto gap-1.5">
                    <SelectValue :placeholder="$t('azureSync.board')" />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">{{
                        $t('azureSync.allBoards')
                    }}</SelectItem>
                    <SelectItem
                        v-for="name in azureBoards"
                        :key="name"
                        :value="name"
                    >
                        {{ name }}
                    </SelectItem>
                </SelectContent>
            </Select>
            <div class="relative">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="ticketQuery"
                    type="search"
                    inputmode="search"
                    class="h-8 w-40 pl-8"
                    :placeholder="$t('board.ticketFilter')"
                    :aria-label="$t('board.ticketFilter')"
                    data-test="board-ticket-filter"
                    @keydown.enter.prevent="openTicket"
                    @keydown.esc="ticketQuery = ''"
                />
            </div>
            <Label
                v-if="readinessAuto"
                class="ml-auto flex items-center gap-2 text-sm font-normal text-muted-foreground"
                :title="$t('board.readinessAutoHelp')"
            >
                <Switch
                    :model-value="readinessAuto.enabled"
                    :disabled="!readinessAuto.canToggle"
                    @update:model-value="toggleReadinessAuto"
                />
                {{ $t('board.readinessAuto') }}
                <span
                    v-if="readinessAuto.paused"
                    class="text-xs text-amber-700 dark:text-amber-400"
                >
                    {{ $t('board.readinessPaused') }}
                </span>
            </Label>
            <Label
                class="flex items-center gap-2 text-sm font-normal text-muted-foreground"
                :class="{ 'ml-auto': !readinessAuto }"
            >
                <Switch
                    :model-value="showArchived"
                    @update:model-value="toggleArchived"
                />
                {{ $t('board.showArchived') }}
            </Label>
            <AgentAutoStartSwitch
                v-if="project && agent"
                :project-key="project.key"
                :enabled="agent.autoStart.enabled"
                :max-running="agent.autoStart.maxRunning"
                :auto-merge="agent.autoMerge"
            />
            <StartStartableButton
                v-if="project && agent"
                :project-key="project.key"
                :repository="agent.repository"
                :startable="agent.startable"
            />
            <Button v-if="buildStatus" variant="outline" size="sm" as-child>
                <Link :href="buildStatusIndex()">
                    <Server class="size-4" />
                    {{ $t('build.openStatus') }}
                </Link>
            </Button>
            <Button
                variant="outline"
                size="sm"
                class="lg:hidden"
                @click="epicSheetOpen = true"
            >
                <Layers class="size-4" />
                {{ $t('board.epics') }}
            </Button>
            <Button
                variant="outline"
                size="sm"
                class="lg:hidden"
                @click="notesSheetOpen = true"
            >
                <NotebookText class="size-4" />
                {{ $t('notes.title') }}
            </Button>
        </div>

        <Sheet v-model:open="notesSheetOpen">
            <SheetContent side="right" class="w-80 gap-0 p-0">
                <SheetHeader class="border-b">
                    <SheetTitle>{{ $t('notes.title') }}</SheetTitle>
                    <SheetDescription class="sr-only">
                        {{ $t('notes.panelDescription') }}
                    </SheetDescription>
                </SheetHeader>
                <NotesPanel
                    class="min-h-0 flex-1"
                    :notes="notes"
                    :show-project="!project"
                    :project-key="project?.key"
                />
            </SheetContent>
        </Sheet>

        <Sheet v-model:open="epicSheetOpen">
            <SheetContent side="right" class="w-80 gap-0 p-0">
                <SheetHeader class="border-b">
                    <SheetTitle>{{ $t('board.epics') }}</SheetTitle>
                    <SheetDescription class="sr-only">
                        {{ $t('board.epicsDescription') }}
                    </SheetDescription>
                </SheetHeader>
                <EpicPanel
                    v-model:show-all="showAllEpics"
                    class="min-h-0 flex-1"
                    :epics="shownEpics"
                    :grouped="!project"
                    :focus="epicFocus"
                    @toggle="toggleEpicFocus"
                />
            </SheetContent>
        </Sheet>

        <div class="flex min-h-0 flex-1 gap-3">
            <div class="flex min-h-0 min-w-0 flex-1 gap-3 overflow-x-auto pb-1">
                <div
                    v-for="column in columns"
                    :key="column.key"
                    class="flex min-h-0 w-72 shrink-0 flex-col overflow-hidden rounded-xl border transition-colors lg:min-w-40 lg:shrink"
                    :class="
                        dragOverKey === column.key
                            ? 'border-primary/50 ring-2 ring-primary/30'
                            : 'border-sidebar-border/70 dark:border-sidebar-border'
                    "
                    @dragover.prevent="dragOverKey = column.key"
                    @dragleave="dragOverKey = null"
                    @drop="onDrop($event, column)"
                >
                    <div
                        class="h-1 w-full shrink-0"
                        :class="column.colorClass"
                        :style="
                            column.color
                                ? { backgroundColor: column.color }
                                : {}
                        "
                    />

                    <h2
                        class="flex shrink-0 items-center gap-2 px-3 py-2.5 text-xs font-medium"
                    >
                        <span
                            class="size-2 rounded-full"
                            :class="column.colorClass"
                            :style="
                                column.color
                                    ? { backgroundColor: column.color }
                                    : {}
                            "
                        />
                        <span class="tracking-tight">{{ column.label }}</span>
                        <span
                            class="ml-auto inline-flex min-w-5 justify-center rounded-full bg-muted px-1.5 py-0.5 text-[11px] font-medium text-muted-foreground tabular-nums"
                        >
                            {{ issuesByColumn.get(column.key)?.length }}
                        </span>
                    </h2>

                    <div
                        class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto bg-muted/30 p-2 transition-colors"
                        :class="
                            dragOverKey === column.key ? 'bg-accent/40' : ''
                        "
                    >
                        <template
                            v-for="(issue, index) in issuesByColumn.get(
                                column.key,
                            ) ?? []"
                            :key="issue.identifier"
                        >
                            <p
                                v-if="
                                    groupStart(
                                        issuesByColumn.get(column.key) ?? [],
                                        index,
                                    ) !== null
                                "
                                class="px-1 pt-1 text-[11px] font-medium text-muted-foreground"
                            >
                                {{
                                    $t(
                                        `board.backlogGroups.${groupStart(issuesByColumn.get(column.key) ?? [], index)}`,
                                    )
                                }}
                            </p>
                            <Link
                                :href="show({ issue: issue.identifier })"
                                draggable="true"
                                class="group flex cursor-grab flex-col gap-2 overflow-hidden rounded-lg border bg-card p-3 text-sm shadow-xs transition-all hover:-translate-y-px hover:shadow-md active:cursor-grabbing"
                                :class="[
                                    draggingId === issue.identifier
                                        ? 'border-primary opacity-60'
                                        : 'border-sidebar-border/70 dark:border-sidebar-border',
                                    issue.archivedAt ? 'opacity-60' : '',
                                    cannotStart(issue)
                                        ? 'opacity-55 hover:opacity-100'
                                        : '',
                                    hoverClass(issue),
                                ]"
                                :style="hoverStyle(issue)"
                                @dragstart="onDragStart($event, issue)"
                                @dragend="onDragEnd"
                                @dragover="onCardDragOver($event, issue)"
                            >
                                <div
                                    class="flex flex-wrap items-center gap-x-2 gap-y-1"
                                >
                                    <PriorityBars :priority="issue.priority" />
                                    <span
                                        class="font-mono text-xs text-muted-foreground"
                                    >
                                        {{ issue.identifier }}
                                    </span>
                                    <DevProgressBadge
                                        v-if="issue.devProgress != null"
                                        :percent="issue.devProgress"
                                    />
                                    <ReadinessBadge
                                        v-else-if="
                                            issue.ready != null &&
                                            (startStatus(issue) === null ||
                                                issue.readinessScore != null)
                                        "
                                        :ready="issue.ready"
                                        :score="issue.readinessScore ?? null"
                                        :can-start="
                                            startStatus(issue) === null &&
                                            (issue.readinessCanStart ?? false)
                                        "
                                    />
                                    <BuildBadge
                                        v-if="buildBadges[issue.identifier]"
                                        :badge="buildBadges[issue.identifier]"
                                    />
                                    <Badge
                                        v-if="issue.originatingReport"
                                        variant="secondary"
                                        class="ml-auto h-5 px-1.5 text-[10px] font-normal"
                                        :title="
                                            $t('issue.filedBy', {
                                                source: issue.originatingReport
                                                    .label,
                                            })
                                        "
                                    >
                                        {{ issue.originatingReport.label }}
                                    </Badge>
                                    <Badge
                                        variant="outline"
                                        class="h-5 px-1.5 text-[10px] font-normal"
                                        :class="{
                                            'ml-auto': !issue.originatingReport,
                                        }"
                                    >
                                        {{ $t(`issueType.${issue.type}`) }}
                                    </Badge>
                                </div>

                                <span
                                    v-if="isOnBoard(issue.parent)"
                                    class="inline-flex max-w-full items-center gap-1.5 self-start rounded-full border px-2 py-0.5 text-[11px] font-medium text-foreground/80"
                                    :style="{
                                        backgroundColor: `${epicColor(issue.parent.id)}1f`,
                                        borderColor: `${epicColor(issue.parent.id)}59`,
                                    }"
                                    :title="`${issue.parent.identifier} · ${issue.parent.title}`"
                                >
                                    <span
                                        class="size-1.5 shrink-0 rounded-full"
                                        :style="{
                                            backgroundColor: epicColor(
                                                issue.parent.id,
                                            ),
                                        }"
                                    />
                                    <span class="truncate">{{
                                        issue.parent.title
                                    }}</span>
                                </span>

                                <span
                                    class="line-clamp-2 font-medium tracking-tight"
                                >
                                    {{ issue.title }}
                                </span>

                                <StartStatusChip
                                    v-if="startStatus(issue)"
                                    :status="startStatus(issue)!"
                                    :blocked-by="issue.blockedBy"
                                />

                                <div
                                    v-if="issue.labels.length"
                                    class="flex flex-wrap items-center gap-1"
                                >
                                    <LabelBadge
                                        v-for="label in issue.labels"
                                        :key="label.id"
                                        :name="label.name"
                                        :color="label.color"
                                    />
                                </div>

                                <p
                                    v-if="
                                        issue.archivedAt && issue.archiveReason
                                    "
                                    class="line-clamp-2 text-xs text-muted-foreground"
                                >
                                    {{ issue.archiveReason }}
                                </p>

                                <div
                                    v-if="hasMeta(issue)"
                                    class="flex items-center gap-2 pt-0.5"
                                >
                                    <PersonAvatar
                                        v-if="assigneePerson(issue)"
                                        :person="assigneePerson(issue)!"
                                    />

                                    <Badge
                                        v-if="issue.archivedAt"
                                        variant="secondary"
                                        class="h-5 px-1.5 text-[10px] font-normal"
                                    >
                                        {{ $t('issue.archived') }}
                                    </Badge>
                                </div>
                            </Link>
                        </template>

                        <p
                            v-if="issuesByColumn.get(column.key)?.length === 0"
                            class="px-2 py-6 text-center text-xs text-muted-foreground/60"
                        >
                            {{ $t('board.emptyColumn') }}
                        </p>

                        <Button
                            v-if="column.done && olderDone > 0"
                            variant="ghost"
                            size="sm"
                            class="shrink-0 text-xs text-muted-foreground"
                            @click="showOlderDone"
                        >
                            {{
                                $t('board.showOlderDone', { count: olderDone })
                            }}
                        </Button>
                    </div>
                </div>
            </div>

            <aside
                v-if="!epicPanelCollapsed"
                class="sticky top-4 hidden max-h-[calc(100svh-10rem)] w-72 shrink-0 flex-col overflow-hidden rounded-xl border border-sidebar-border/70 lg:flex dark:border-sidebar-border"
            >
                <h2
                    class="flex shrink-0 items-center gap-2 border-b px-3 py-2.5 text-xs font-medium"
                >
                    <Layers class="size-3.5 text-muted-foreground" />
                    <span class="tracking-tight">{{ $t('board.epics') }}</span>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="ml-auto size-6"
                        :aria-label="$t('board.hideEpics')"
                        :title="$t('board.hideEpics')"
                        @click="epicPanelCollapsed = true"
                    >
                        <PanelRightClose class="size-3.5" />
                    </Button>
                </h2>
                <EpicPanel
                    v-model:show-all="showAllEpics"
                    class="min-h-0 flex-1"
                    :epics="shownEpics"
                    :grouped="!project"
                    :focus="epicFocus"
                    :dragging="draggingIssue"
                    @toggle="toggleEpicFocus"
                    @hover="epicHover = $event"
                    @drop="onEpicDrop"
                />
            </aside>
            <button
                v-else
                type="button"
                class="hidden w-9 shrink-0 flex-col items-center gap-2 rounded-xl border border-sidebar-border/70 py-3 text-xs font-medium text-muted-foreground transition-colors hover:bg-accent/50 hover:text-foreground lg:flex dark:border-sidebar-border"
                :aria-label="$t('board.showEpics')"
                :title="$t('board.showEpics')"
                @click="epicPanelCollapsed = false"
            >
                <PanelRightOpen class="size-3.5" />
                <span class="[writing-mode:vertical-rl]">{{
                    $t('board.epics')
                }}</span>
            </button>

            <aside
                v-if="!notesPanelCollapsed"
                class="sticky top-4 hidden max-h-[calc(100svh-10rem)] w-72 shrink-0 flex-col overflow-hidden rounded-xl border border-sidebar-border/70 lg:flex dark:border-sidebar-border"
            >
                <h2
                    class="flex shrink-0 items-center gap-2 border-b px-3 py-2.5 text-xs font-medium"
                >
                    <NotebookText class="size-3.5 text-muted-foreground" />
                    <span class="tracking-tight">{{ $t('notes.title') }}</span>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="ml-auto size-6"
                        :aria-label="$t('notes.hide')"
                        :title="$t('notes.hide')"
                        @click="notesPanelCollapsed = true"
                    >
                        <PanelRightClose class="size-3.5" />
                    </Button>
                </h2>
                <NotesPanel
                    class="min-h-0 flex-1"
                    :notes="notes"
                    :show-project="!project"
                    :project-key="project?.key"
                />
            </aside>
            <button
                v-else
                type="button"
                class="hidden w-9 shrink-0 flex-col items-center gap-2 rounded-xl border border-sidebar-border/70 py-3 text-xs font-medium text-muted-foreground transition-colors hover:bg-accent/50 hover:text-foreground lg:flex dark:border-sidebar-border"
                :aria-label="$t('notes.show')"
                :title="$t('notes.show')"
                @click="notesPanelCollapsed = false"
            >
                <PanelRightOpen class="size-3.5" />
                <span class="[writing-mode:vertical-rl]">{{
                    $t('notes.title')
                }}</span>
            </button>
        </div>
    </div>
</template>
