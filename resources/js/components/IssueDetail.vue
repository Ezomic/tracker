<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Archive,
    ArchiveRestore,
    Bot,
    Check,
    ChevronRight,
    Eye,
    EyeOff,
    ExternalLink,
    FileText,
    GitBranch,
    GitCommit,
    Pencil,
    Plus,
    Sparkles,
    Trash2,
} from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AgentPanel from '@/components/AgentPanel.vue';
import AgentProgress from '@/components/AgentProgress.vue';
import AgentRunList from '@/components/AgentRunList.vue';
import AutoTextarea from '@/components/AutoTextarea.vue';
import ChatThread from '@/components/ChatThread.vue';
import DescriptionHistory from '@/components/DescriptionHistory.vue';
import InputError from '@/components/InputError.vue';
import IssueAttachments from '@/components/IssueAttachments.vue';
import IssuePropertyBar from '@/components/IssuePropertyBar.vue';
import LabelBadge from '@/components/LabelBadge.vue';
import MarkdownEditor from '@/components/MarkdownEditor.vue';
import PullRequestList from '@/components/PullRequestList.vue';
import ReadinessStatus from '@/components/ReadinessStatus.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { getInitials } from '@/composables/useInitials';
import { openBlockers } from '@/lib/agentContext';
import { azureAttachmentId } from '@/lib/azureImages';
import type { GapAnswer, TicketPart } from '@/lib/chatThread';
import { byPart } from '@/lib/chatThread';
import { keepDescription, requestImprovement } from '@/lib/issueImprove';
import {
    assigneeChoice,
    assigneeFields,
    pendingName,
    reporterField,
} from '@/lib/issuePeople';
import { issueTabFrom, urlWithIssueTab } from '@/lib/issueTab';
import type { IssueTab } from '@/lib/issueTab';
import { withDecisions } from '@/lib/readinessAnswers';
import type { ReadinessAnswer } from '@/lib/readinessAnswers';
import {
    archive,
    show,
    unarchive,
    watch as watchIssue,
    update,
    updateAzureBoard,
    updateStatus,
} from '@/routes/issues';
import { show as showAzureImage } from '@/routes/issues/azure-images';
import {
    destroy as destroyComment,
    update as updateComment,
    store as storeComment,
} from '@/routes/issues/comments';
import { store as storeRevision } from '@/routes/issues/description-revisions';
import { destroy as destroyLink } from '@/routes/issues/links';
import {
    answers as foldAnswers,
    store as checkReadiness,
} from '@/routes/issues/readiness';
import type {
    ChatItem,
    DescriptionRevision,
    EpicOption,
    Issue,
    IssueAttachment,
    IssueComment,
    IssueLabel,
    IssueReadiness,
    IssueUser,
    TimelineItem,
} from '@/types';

const props = defineProps<{
    issue: Issue;
    timeline: TimelineItem[];
    epics: EpicOption[];
    labels: IssueLabel[];
    members: IssueUser[];
    canModerateComments: boolean;
    canArchive: boolean;
    currentUserId: number;
    attachments: IssueAttachment[];
    azureBoardOptions?: string[];
    readiness?: IssueReadiness | null;
    canCheckReadiness?: boolean;
    agentRepository?: string | null;
    agentRepositories?: string[];
    chat?: ChatItem[];
    descriptionRevisions?: DescriptionRevision[];
}>();

const { t } = useI18n();
const page = usePage();

// The Claude features get a tab of their own. Each panel already appears only
// when its integration is on for this project (or a past readiness check is
// there to read), so with nothing to show there is no tab bar at all.
const showReadiness = computed(
    () => Boolean(props.canCheckReadiness) || Boolean(props.readiness),
);
const showAgent = computed(() => Boolean(props.agentRepository));
const aiAvailable = computed(() => showReadiness.value || showAgent.value);

const tab = ref<IssueTab>(issueTabFrom(page.url, aiAvailable.value));

function selectTab(value: string | number): void {
    tab.value = value === 'ai' ? 'ai' : 'details';
}

watch(aiAvailable, (available) => {
    if (!available) {
        tab.value = 'details';
    }
});

// Kept in the address bar so the tab can be linked and survives a reload. A
// plain history replace rather than an Inertia visit: switching tabs fetches
// nothing, and Inertia's page state in history.state is carried over.
watch(tab, (value) => {
    window.history.replaceState(
        window.history.state,
        '',
        urlWithIssueTab(window.location.href, value),
    );
});

const form = reactive({
    title: props.issue.title,
    description: props.issue.description ?? '',
    technical: props.issue.technical ?? '',
    type: props.issue.type,
    priority: props.issue.priority,
    // "" and "unassigned" stand in for null; the request normalises both back.
    parentId: props.issue.parent ? String(props.issue.parent.id) : '',
    assigneeId: assigneeChoice(props.issue),
    assigneeName: props.issue.assigneeName ?? '',
    // Shows who filed it until someone else's name is typed in.
    reporter: props.issue.reporterName ?? props.issue.owner?.name ?? '',
    labels: props.issue.labels.map((label) => label.id),
});

// A member or a typed-in name is the assignee, never both. Until a name is
// typed the assignee is left out, so picking "someone else" changes nothing yet.
function peopleFields(): Record<string, string> {
    const reporter = {
        reporter_name: reporterField(form.reporter, props.issue.owner?.name),
    };

    return pendingName(form.assigneeId, form.assigneeName)
        ? reporter
        : {
              ...assigneeFields(form.assigneeId, form.assigneeName),
              ...reporter,
          };
}

const saveState = ref<'idle' | 'saving' | 'saved'>('idle');
const errors = ref<Record<string, string>>({});

// The update endpoint keeps full-form semantics (an omitted `labels` clears
// them), so every autosave sends the whole payload rather than a partial patch.
const save = useDebounceFn(() => {
    router.patch(
        update({ issue: props.issue.identifier }).url,
        {
            title: form.title,
            description: form.description,
            technical: form.technical,
            type: form.type,
            priority: form.priority,
            parent_id: form.parentId,
            ...peopleFields(),
            labels: form.labels,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                saveState.value = 'saving';
            },
            onSuccess: () => {
                errors.value = {};
                saveState.value = 'saved';
            },
            onError: (received) => {
                errors.value = received;
                saveState.value = 'idle';
            },
        },
    );
}, 600);

watch(form, save);

// A reply in the AI tab's chat can change the ticket on the server: take the
// new text, unless the person is typing in that field (their text differs
// from what the page had before).
watch(
    () => props.issue.description,
    (now, before) => {
        if (form.description === (before ?? '')) {
            form.description = now ?? '';
        }
    },
);
watch(
    () => props.issue.technical,
    (now, before) => {
        if (form.technical === (before ?? '')) {
            form.technical = now ?? '';
        }
    },
);

// The current text is kept as a version first, so this step can be undone
// from the history. Saved at once rather than on the autosave debounce, so a
// readiness check that follows reads the new text.
// Azure DevOps images need an Azure sign-in, so they load through the tracker.
function descriptionImage(src: string): string {
    const attachment = azureAttachmentId(src);

    return attachment === null
        ? src
        : showAzureImage({ issue: props.issue.identifier, attachment }).url;
}

// Claude works the answers into the text in the editor, so the ticket says one
// thing and the next check finds no conflict. When that fails, or the text
// changed while Claude worked, they are listed under the decisions heading as
// before. Either way a new check follows, which also clears the waiting state.
// The run building the ticket now: its title and description stay as they are.
const building = computed(() => props.issue.activeAgentRun ?? null);
const answering = ref(false);
// Shown open when there is something in it; the developer's part, so out of the way otherwise.
const technicalOpen = ref((props.issue.technical ?? '').trim() !== '');
const answerError = ref<string | null>(null);

function addAnswers(answers: ReadinessAnswer[]): Promise<void> {
    return addGapAnswers(
        answers.map((answer) => ({ ...answer, part: 'description' })),
    );
}

// Each answer goes in its part of the ticket: technical ones in the technical
// part, the rest in the description.
async function addGapAnswers(answers: GapAnswer[]): Promise<void> {
    if (answering.value) {
        return;
    }

    answering.value = true;
    answerError.value = null;
    const updates: Partial<Record<TicketPart, string>> = {};

    for (const [part, list] of byPart(answers)) {
        const sent = form[part];
        const result = await requestImprovement(
            foldAnswers({ issue: props.issue.identifier }).url,
            { description: sent, answers: list },
        );

        if ('error' in result) {
            answerError.value = result.error ?? t('readiness.foldFailed');
        }

        const folded =
            'description' in result && form[part] === sent
                ? result.description
                : null;
        const text =
            folded ??
            withDecisions(form[part], t('readiness.decisionsHeading'), list);

        if (text !== form[part]) {
            updates[part] = text;
        }
    }

    answering.value = false;

    if (Object.keys(updates).length > 0) {
        void replaceParts(updates, 'before_answers', true);

        return;
    }

    router.post(
        checkReadiness({ issue: props.issue.identifier }).url,
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function replaceDescription(
    description: string,
    reason: 'before_improve' | 'before_restore' | 'before_answers',
    recheck = false,
): Promise<void> {
    return replaceParts({ description }, reason, recheck);
}

async function replaceParts(
    updates: Partial<Record<TicketPart, string>>,
    reason: 'before_improve' | 'before_restore' | 'before_answers',
    recheck = false,
): Promise<void> {
    if (updates.description !== undefined) {
        await keepDescription(
            storeRevision({ issue: props.issue.identifier }).url,
            reason,
        );
        form.description = updates.description;
    }

    if (updates.technical !== undefined) {
        form.technical = updates.technical;
    }

    router.patch(
        update({ issue: props.issue.identifier }).url,
        {
            title: form.title,
            description: form.description,
            technical: form.technical,
            type: form.type,
            priority: form.priority,
            parent_id: form.parentId,
            ...peopleFields(),
            labels: form.labels,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (!recheck) {
                    return;
                }

                router.post(
                    checkReadiness({ issue: props.issue.identifier }).url,
                    {},
                    { preserveScroll: true, preserveState: true },
                );
            },
        },
    );
}

// The board moves the work item in Azure, so it saves on its own.
const azureBoard = ref(props.issue.azureBoard);

watch(azureBoard, (value) => {
    if (value === null) {
        return;
    }

    router.patch(
        updateAzureBoard({ issue: props.issue.identifier }).url,
        { board: value },
        { preserveScroll: true, preserveState: true },
    );
});

// Status has its own endpoint because a plain PATCH ignores the field.
const status = ref(props.issue.status);

watch(status, (value) => {
    router.patch(
        updateStatus({ issue: props.issue.identifier }).url,
        { status: value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                saveState.value = 'saving';
            },
            onSuccess: () => {
                saveState.value = 'saved';
            },
        },
    );
});

function toggleLabel(id: number, checked: boolean) {
    form.labels = checked
        ? [...form.labels, id]
        : form.labels.filter((labelId) => labelId !== id);
}

const selectedLabels = computed(() =>
    props.labels.filter((label) => form.labels.includes(label.id)),
);

const archiveOpen = ref(false);
const archiveReason = ref('');

function archiveIssue() {
    router.post(
        archive({ issue: props.issue.identifier }).url,
        { reason: archiveReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                archiveOpen.value = false;
                archiveReason.value = '';
            },
        },
    );
}

// Grouped by relation so "Blocked by" reads as a list rather than a repeated
// label on every row.
const groupedLinks = computed(() => {
    const groups = new Map<
        string,
        { relation: string; label: string; links: Issue['links'] }
    >();

    for (const link of props.issue.links) {
        const group = groups.get(link.relation) ?? {
            relation: link.relation,
            label: link.label,
            links: [],
        };
        group.links.push(link);
        groups.set(link.relation, group);
    }

    return [...groups.values()];
});

function removeLink(id: number) {
    router.delete(
        destroyLink({ issue: props.issue.identifier, link: id }).url,
        {
            preserveScroll: true,
        },
    );
}

function toggleWatch() {
    const url = watchIssue({ issue: props.issue.identifier }).url;

    if (props.issue.watching) {
        router.delete(url, { preserveScroll: true });

        return;
    }

    router.post(url, {}, { preserveScroll: true });
}

function unarchiveIssue() {
    router.post(
        unarchive({ issue: props.issue.identifier }).url,
        {},
        { preserveScroll: true },
    );
}

const commentBody = ref('');
const commentError = ref<string | null>(null);

function postComment() {
    if (commentBody.value.trim() === '') {
        return;
    }

    commentError.value = null;

    router.post(
        storeComment({ issue: props.issue.identifier }).url,
        { body: commentBody.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                commentBody.value = '';
            },
            onError: (received) => {
                commentError.value = received.body ?? null;
            },
        },
    );
}

const editingCommentId = ref<number | null>(null);
const editingBody = ref('');

function startEditing(comment: { id: number; body: string }) {
    editingCommentId.value = comment.id;
    editingBody.value = comment.body;
}

function cancelEditing() {
    editingCommentId.value = null;
    editingBody.value = '';
}

function saveComment(comment: { id: number }) {
    if (editingBody.value.trim() === '') {
        return;
    }

    router.patch(
        updateComment({
            issue: props.issue.identifier,
            comment: comment.id,
        }).url,
        { body: editingBody.value },
        { preserveScroll: true, onSuccess: cancelEditing },
    );
}

function removeComment(comment: IssueComment) {
    router.delete(
        destroyComment({ issue: props.issue.identifier, comment: comment.id })
            .url,
        { preserveScroll: true },
    );
}

const canRemoveComment = (comment: IssueComment) =>
    props.canModerateComments || comment.user?.id === props.currentUserId;

// Only the author edits. A moderator can remove a comment but not rewrite it.
const canEditComment = (comment: { user: IssueUser | null }) =>
    comment.user?.id === props.currentUserId;

function formatTimestamp(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function describeActivity(
    item: Extract<TimelineItem, { kind: 'activity' }>,
): string {
    const data = item.data ?? {};

    switch (item.type) {
        case 'created':
            return t('activity.created');
        case 'status_changed':
            return t('activity.statusTo', {
                status: t(`status.${data.to}`),
            });
        case 'assigned':
            return data.to
                ? t('activity.assignedTo', { name: data.to })
                : t('activity.unassigned');
        case 'archived':
            return data.reason
                ? t('activity.archivedReason', { reason: data.reason })
                : t('activity.archived');
        case 'unarchived':
            return t('activity.unarchived');
        case 'priority_changed':
            return t('activity.priorityTo', {
                priority: t(`priority.${data.to}`),
            });
        case 'type_changed':
            return t('activity.typeTo', {
                type: t(`issueType.${data.to}`),
            });
        case 'renamed':
            return t('activity.renamed', { title: data.to });
        case 'description_edited':
            return t('activity.descriptionEdited');
        case 'technical_edited':
            return t('activity.technicalEdited');
        case 'parent_changed':
            return data.to
                ? t('activity.parentSet', { parent: data.to })
                : t('activity.parentCleared');
        case 'label_added':
            return t('activity.labelAdded', { name: data.name });
        case 'label_removed':
            return t('activity.labelRemoved', { name: data.name });
        case 'attachment_added':
            return t('activity.attachmentAdded', { name: data.name });
        case 'attachment_removed':
            return t('activity.attachmentRemoved', { name: data.name });
        case 'pr_opened':
            return t('activity.prOpened');
        case 'pr_merged':
            return t('activity.prMerged');
        case 'agent_started':
            return t('activity.agentStarted');
        case 'agent_next_failed':
            return t('activity.agentNextFailed', {
                repository: data.repository,
            });
        case 'agent_finished':
            return data.conclusion === 'success'
                ? t('activity.agentFinished')
                : t('activity.agentFinishedWithoutPr');
        case 'readiness_checked':
            return data.ready
                ? t('activity.readinessReady')
                : t('activity.readinessNotReady');
        case 'azure_conflict': {
            const field = t(`activity.azureFields.${data.field}`);

            return data.lost && data.field !== 'description'
                ? t('activity.azureConflictLost', { field, lost: data.lost })
                : t('activity.azureConflict', { field });
        }
        default:
            return item.type.replace(/_/g, ' ');
    }
}

const doneChildrenCount = computed(
    () =>
        props.issue.children.filter((child) => child.status === 'done').length,
);

const childProgress = computed(() =>
    props.issue.children.length === 0
        ? 0
        : Math.round(
              (doneChildrenCount.value / props.issue.children.length) * 100,
          ),
);

const statusDot: Record<Issue['status'], string> = {
    backlog: 'bg-muted-foreground/50',
    in_progress: 'bg-primary',
    in_review: 'bg-sky-500',
    done: 'bg-emerald-500',
};
</script>

<template>
    <div
        class="flex items-center gap-2 border-b border-sidebar-border/70 px-4 py-2.5 text-sm dark:border-sidebar-border"
    >
        <span class="text-muted-foreground">{{ issue.project.key }}</span>
        <span class="text-muted-foreground/50">/</span>
        <span class="font-mono text-muted-foreground">
            {{ issue.identifier }}
        </span>
        <span
            v-if="issue.archivedAt"
            class="ml-1 inline-flex items-center gap-1.5 rounded-full border border-border px-2 py-0.5 text-xs text-muted-foreground"
            :title="issue.archiveReason ?? undefined"
        >
            <Archive class="size-3" />
            {{ $t('issue.archived') }}
        </span>

        <div class="ml-auto flex items-center gap-3">
            <span
                v-if="saveState !== 'idle'"
                class="flex items-center gap-1.5 text-xs text-muted-foreground"
            >
                <Check
                    v-if="saveState === 'saved'"
                    class="size-3.5 text-emerald-500"
                />
                {{
                    saveState === 'saving'
                        ? $t('issue.saving')
                        : $t('issue.saved')
                }}
            </span>

            <template v-if="canArchive">
                <Button
                    v-if="issue.archivedAt"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="unarchiveIssue"
                >
                    <ArchiveRestore class="size-4" />
                    {{ $t('issue.unarchive') }}
                </Button>
                <Button
                    v-else
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="archiveOpen = true"
                >
                    <Archive class="size-4" />
                    {{ $t('issue.archive') }}
                </Button>
            </template>
        </div>
    </div>

    <p
        v-if="issue.archivedAt && issue.archiveReason"
        class="px-4 pt-4 text-sm text-muted-foreground"
    >
        <span class="font-medium text-foreground">
            {{ $t('issue.archivedBanner') }}
        </span>
        {{ issue.archiveReason }}
    </p>

    <Tabs
        :model-value="tab"
        :unmount-on-hide="false"
        class="flex-1 gap-0"
        @update:model-value="selectTab"
    >
        <div
            v-if="aiAvailable"
            class="border-b border-sidebar-border/70 px-4 py-2 dark:border-sidebar-border"
        >
            <TabsList>
                <TabsTrigger
                    value="details"
                    class="px-3"
                    data-test="issue-tab-details"
                >
                    <FileText />
                    {{ $t('issue.tabDetails') }}
                </TabsTrigger>
                <TabsTrigger value="ai" class="px-3" data-test="issue-tab-ai">
                    <Sparkles />
                    {{ $t('issue.tabAi') }}
                </TabsTrigger>
            </TabsList>
        </div>

        <TabsContent value="details">
            <div
                class="grid flex-1 items-start lg:grid-cols-[minmax(0,1fr)_272px]"
            >
                <div class="flex min-w-0 flex-col gap-6 p-4 lg:p-6">
                    <div class="grid gap-1.5">
                        <Input
                            v-model="form.title"
                            :readonly="building !== null"
                            data-test="issue-title"
                            required
                            class="h-auto border-0 bg-transparent px-0 py-0 text-xl font-medium shadow-none focus-visible:ring-0 dark:bg-transparent"
                        />
                        <p
                            v-if="issue.parent"
                            class="text-sm text-muted-foreground"
                        >
                            {{ $t('issue.partOf') }}
                            <Link
                                :href="show({ issue: issue.parent.identifier })"
                                class="text-foreground hover:underline"
                            >
                                {{ issue.parent.identifier }} —
                                {{ issue.parent.title }}
                            </Link>
                        </p>
                        <InputError :message="errors.title" />
                    </div>

                    <div class="grid gap-1.5">
                        <IssuePropertyBar
                            v-model:status="status"
                            v-model:priority="form.priority"
                            v-model:type="form.type"
                            v-model:assignee-id="form.assigneeId"
                            v-model:assignee-name="form.assigneeName"
                            :members="members"
                        />
                        <InputError :message="errors.assignee_id" />
                        <InputError :message="errors.assignee_name" />
                    </div>

                    <div class="grid gap-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <Label
                                for="description"
                                class="text-xs text-muted-foreground"
                            >
                                {{ $t('common.description') }}
                            </Label>
                            <DescriptionHistory
                                v-if="(descriptionRevisions ?? []).length > 0"
                                :revisions="descriptionRevisions ?? []"
                                :can-restore="canArchive && building === null"
                                @restore="
                                    (text) =>
                                        replaceDescription(
                                            text,
                                            'before_restore',
                                        )
                                "
                            />
                        </div>
                        <MarkdownEditor
                            v-model="form.description"
                            name="description"
                            :rows="3"
                            :placeholder="$t('newIssue.descriptionPlaceholder')"
                            :initial-mode="
                                form.description.trim() === ''
                                    ? 'write'
                                    : 'preview'
                            "
                            :image-url="descriptionImage"
                            :readonly="building !== null"
                        />
                        <p
                            v-if="building !== null"
                            class="text-xs text-muted-foreground"
                        >
                            {{ $t('agent.locked') }}
                        </p>
                        <InputError :message="errors.description" />
                    </div>

                    <Collapsible
                        v-model:open="technicalOpen"
                        class="grid gap-1.5"
                    >
                        <CollapsibleTrigger
                            class="flex items-center gap-1 justify-self-start text-xs text-muted-foreground hover:text-foreground"
                        >
                            <ChevronRight
                                class="size-3.5 transition-transform"
                                :class="{ 'rotate-90': technicalOpen }"
                            />
                            {{ $t('issue.technical') }}
                            <span
                                v-if="
                                    !technicalOpen &&
                                    form.technical.trim() !== ''
                                "
                                class="text-muted-foreground"
                            >
                                · {{ $t('issue.technicalFilled') }}
                            </span>
                        </CollapsibleTrigger>
                        <CollapsibleContent class="grid gap-1.5">
                            <p class="text-xs text-muted-foreground">
                                {{ $t('issue.technicalHelp') }}
                            </p>
                            <MarkdownEditor
                                v-model="form.technical"
                                name="technical"
                                :rows="3"
                                :placeholder="$t('issue.technicalPlaceholder')"
                                :initial-mode="
                                    form.technical.trim() === ''
                                        ? 'write'
                                        : 'preview'
                                "
                                :image-url="descriptionImage"
                                :readonly="building !== null"
                            />
                            <InputError :message="errors.technical" />
                        </CollapsibleContent>
                    </Collapsible>

                    <div
                        v-if="issue.children.length > 0"
                        class="overflow-hidden rounded-xl border border-sidebar-border/70 dark:border-sidebar-border"
                    >
                        <div
                            class="flex items-center gap-3 border-b border-sidebar-border/70 bg-muted/50 px-3 py-2 dark:border-sidebar-border"
                        >
                            <span class="text-xs text-muted-foreground">
                                {{ $t('issue.subIssues') }}
                            </span>
                            <div class="ml-auto flex items-center gap-2">
                                <div
                                    class="h-1 w-16 overflow-hidden rounded-full bg-muted"
                                >
                                    <div
                                        class="h-full rounded-full bg-emerald-500"
                                        :style="{ width: `${childProgress}%` }"
                                    />
                                </div>
                                <span class="text-xs text-muted-foreground">
                                    {{
                                        $t('issue.subDone', {
                                            done: doneChildrenCount,
                                            total: issue.children.length,
                                        })
                                    }}
                                </span>
                            </div>
                        </div>
                        <Link
                            v-for="child in issue.children"
                            :key="child.identifier"
                            :href="show({ issue: child.identifier })"
                            class="flex items-center gap-2 border-b border-sidebar-border/70 px-3 py-2 text-sm last:border-b-0 hover:bg-accent dark:border-sidebar-border"
                        >
                            <span
                                class="size-2 shrink-0 rounded-full"
                                :class="statusDot[child.status]"
                            />
                            <span
                                class="font-mono text-xs text-muted-foreground"
                            >
                                {{ child.identifier }}
                            </span>
                            <span class="truncate">{{ child.title }}</span>
                        </Link>
                    </div>

                    <IssueAttachments
                        class="border-t border-sidebar-border/70 pt-5 dark:border-sidebar-border"
                        :issue-identifier="issue.identifier"
                        :attachments="attachments"
                        :can-upload="canArchive"
                    />

                    <div
                        class="flex flex-col gap-4 border-t border-sidebar-border/70 pt-5 dark:border-sidebar-border"
                    >
                        <h2 class="text-sm font-medium">
                            {{ $t('activity.title') }}
                        </h2>

                        <div
                            v-if="timeline.length > 0"
                            class="flex flex-col gap-4"
                        >
                            <template
                                v-for="item in timeline"
                                :key="`${item.kind}-${item.id}`"
                            >
                                <div
                                    v-if="item.kind === 'comment'"
                                    class="flex gap-3"
                                >
                                    <Avatar class="size-8 shrink-0">
                                        <AvatarFallback class="text-xs">
                                            {{
                                                getInitials(
                                                    item.user?.name ??
                                                        item.authorName ??
                                                        undefined,
                                                )
                                            }}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2">
                                            <span class="text-sm font-medium">
                                                {{
                                                    item.user?.name ??
                                                    item.authorName ??
                                                    $t('issue.unknown')
                                                }}
                                            </span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{
                                                    formatTimestamp(
                                                        item.createdAt,
                                                    )
                                                }}
                                            </span>
                                            <span
                                                v-if="item.editedAt"
                                                class="text-xs text-muted-foreground"
                                                :title="
                                                    formatTimestamp(
                                                        item.editedAt,
                                                    )
                                                "
                                            >
                                                · {{ $t('activity.edited') }}
                                            </span>
                                            <Button
                                                v-if="
                                                    canEditComment(item) &&
                                                    editingCommentId !== item.id
                                                "
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                class="ml-auto size-7 shrink-0 text-muted-foreground"
                                                @click="startEditing(item)"
                                            >
                                                <Pencil class="size-3.5" />
                                            </Button>
                                            <Button
                                                v-if="canRemoveComment(item)"
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                class="size-7 shrink-0 text-muted-foreground hover:text-destructive"
                                                :class="{
                                                    'ml-auto':
                                                        !canEditComment(item) ||
                                                        editingCommentId ===
                                                            item.id,
                                                }"
                                                @click="removeComment(item)"
                                            >
                                                <Trash2 class="size-3.5" />
                                            </Button>
                                        </div>
                                        <div
                                            v-if="editingCommentId === item.id"
                                            class="mt-1 flex flex-col gap-2"
                                        >
                                            <AutoTextarea
                                                v-model="editingBody"
                                                class="text-sm"
                                            />
                                            <div class="flex gap-2">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    @click="saveComment(item)"
                                                >
                                                    {{ $t('activity.save') }}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    @click="cancelEditing"
                                                >
                                                    {{ $t('common.cancel') }}
                                                </Button>
                                            </div>
                                        </div>
                                        <p
                                            v-else
                                            class="mt-0.5 text-sm whitespace-pre-wrap"
                                        >
                                            {{ item.body }}
                                        </p>
                                    </div>
                                </div>

                                <div
                                    v-else-if="item.kind === 'commit'"
                                    class="flex items-center gap-2 pl-1 text-xs text-muted-foreground"
                                >
                                    <GitCommit class="size-3.5 shrink-0" />
                                    <span class="min-w-0 truncate">
                                        <a
                                            v-if="item.url"
                                            :href="item.url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="font-mono text-foreground hover:underline"
                                        >
                                            {{ item.shortSha }}
                                        </a>
                                        <span
                                            v-else
                                            class="font-mono text-foreground"
                                        >
                                            {{ item.shortSha }}
                                        </span>
                                        {{ item.message.split('\n')[0] }}
                                        <span v-if="item.authorName">
                                            — {{ item.authorName }}
                                        </span>
                                    </span>
                                    <span class="shrink-0">
                                        · {{ formatTimestamp(item.createdAt) }}
                                    </span>
                                </div>

                                <div
                                    v-else
                                    class="flex items-center gap-2 pl-1 text-xs text-muted-foreground"
                                >
                                    <span
                                        class="size-1.5 shrink-0 rounded-full bg-muted-foreground/40"
                                    />
                                    <span>
                                        <span
                                            class="font-medium text-foreground"
                                        >
                                            {{
                                                item.user?.name ??
                                                (item.type === 'azure_conflict'
                                                    ? 'Azure Boards'
                                                    : item.type ===
                                                            'agent_finished' ||
                                                        item.type ===
                                                            'agent_next_failed'
                                                      ? 'Claude'
                                                      : $t('activity.someone'))
                                            }}
                                        </span>
                                        {{ describeActivity(item) }}
                                    </span>
                                    <span class="shrink-0">
                                        · {{ formatTimestamp(item.createdAt) }}
                                    </span>
                                </div>
                            </template>
                        </div>
                        <p v-else class="text-sm text-muted-foreground">
                            {{ $t('activity.empty') }}
                        </p>

                        <div class="flex flex-col gap-2 pt-2">
                            <AutoTextarea
                                v-model="commentBody"
                                rows="2"
                                :placeholder="$t('comments.placeholder')"
                                class="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                            />
                            <InputError
                                v-if="commentError"
                                :message="commentError"
                            />
                            <div>
                                <Button
                                    type="button"
                                    size="sm"
                                    :disabled="commentBody.trim() === ''"
                                    @click="postComment"
                                >
                                    {{ $t('comments.add') }}
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>

                <aside
                    class="flex flex-col gap-6 p-4 lg:sticky lg:top-0 lg:border-l lg:border-sidebar-border/70 lg:p-6 dark:lg:border-sidebar-border"
                >
                    <div v-if="labels.length > 0" class="grid gap-2">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.labels') }}
                        </Label>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <LabelBadge
                                v-for="label in selectedLabels"
                                :key="label.id"
                                :name="label.name"
                                :color="label.color"
                            />
                            <DropdownMenu>
                                <DropdownMenuTrigger
                                    class="inline-flex size-6 items-center justify-center rounded-full border border-dashed border-border text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                                    :aria-label="$t('issue.addLabel')"
                                >
                                    <Plus class="size-3.5" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start">
                                    <DropdownMenuCheckboxItem
                                        v-for="label in labels"
                                        :key="label.id"
                                        :model-value="
                                            form.labels.includes(label.id)
                                        "
                                        @update:model-value="
                                            (checked) =>
                                                toggleLabel(label.id, checked)
                                        "
                                        @select.prevent
                                    >
                                        <LabelBadge
                                            :name="label.name"
                                            :color="label.color"
                                        />
                                    </DropdownMenuCheckboxItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                        <InputError :message="errors.labels" />
                    </div>

                    <div
                        v-if="issue.children.length === 0"
                        class="grid gap-1.5"
                    >
                        <Label
                            for="parent_id"
                            class="text-xs text-muted-foreground"
                        >
                            {{ $t('issue.epic') }}
                        </Label>
                        <Select v-model="form.parentId">
                            <SelectTrigger id="parent_id" class="w-full">
                                <SelectValue
                                    :placeholder="$t('newIssue.noEpic')"
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="epic in epics"
                                    :key="epic.id"
                                    :value="String(epic.id)"
                                >
                                    {{ epic.identifier }} — {{ epic.title }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="errors.parent_id" />
                    </div>

                    <div class="grid gap-1.5">
                        <Label
                            for="reporter"
                            class="text-xs text-muted-foreground"
                        >
                            {{ $t('issue.reporter') }}
                        </Label>
                        <Input
                            id="reporter"
                            v-model="form.reporter"
                            maxlength="255"
                            :placeholder="
                                issue.owner?.name ?? $t('issue.unknown')
                            "
                        />
                        <p
                            v-if="
                                issue.owner &&
                                reporterField(
                                    form.reporter,
                                    issue.owner.name,
                                ) !== ''
                            "
                            class="text-xs text-muted-foreground"
                        >
                            {{
                                $t('issue.filedByMember', {
                                    name: issue.owner.name,
                                })
                            }}
                        </p>
                        <InputError :message="errors.reporter_name" />
                    </div>

                    <div v-if="groupedLinks.length > 0" class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.links') }}
                        </Label>
                        <div
                            v-for="group in groupedLinks"
                            :key="group.relation"
                            class="grid gap-1"
                        >
                            <span class="text-xs text-muted-foreground">{{
                                group.label
                            }}</span>
                            <div
                                v-for="link in group.links"
                                :key="link.id"
                                class="flex items-center gap-1.5 text-sm"
                            >
                                <span
                                    class="size-1.5 shrink-0 rounded-full"
                                    :class="
                                        link.issue.status === 'done'
                                            ? 'bg-emerald-500'
                                            : 'bg-muted-foreground/50'
                                    "
                                />
                                <Link
                                    :href="
                                        show({ issue: link.issue.identifier })
                                    "
                                    class="truncate hover:underline"
                                    :title="link.issue.title"
                                >
                                    <span class="font-mono text-xs">{{
                                        link.issue.identifier
                                    }}</span>
                                    {{ link.issue.title }}
                                </Link>
                                <button
                                    type="button"
                                    class="ml-auto shrink-0 text-muted-foreground hover:text-destructive"
                                    @click="removeLink(link.id)"
                                >
                                    <Trash2 class="size-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.watching') }}
                        </Label>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="justify-start"
                            @click="toggleWatch"
                        >
                            <Eye v-if="issue.watching" class="size-4" />
                            <EyeOff v-else class="size-4" />
                            <span>{{
                                issue.watching
                                    ? $t('issue.watchingOn')
                                    : $t('issue.watchingOff')
                            }}</span>
                            <span
                                v-if="issue.watcherCount > 0"
                                class="ml-auto text-xs text-muted-foreground"
                                >{{ issue.watcherCount }}</span
                            >
                        </Button>
                    </div>

                    <div v-if="issue.originatingReport" class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.reportedFrom') }}
                        </Label>
                        <a
                            v-if="issue.originatingReport.url"
                            :href="issue.originatingReport.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 text-sm hover:underline"
                        >
                            <ExternalLink
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate"
                                >{{ issue.originatingReport.label
                                }}<template
                                    v-if="issue.originatingReport.reference"
                                >
                                    #{{
                                        issue.originatingReport.reference
                                    }}</template
                                ></span
                            >
                        </a>
                        <p
                            v-else
                            class="inline-flex items-center gap-1.5 text-sm"
                        >
                            <ExternalLink
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate"
                                >{{ issue.originatingReport.label
                                }}<template
                                    v-if="issue.originatingReport.reference"
                                >
                                    #{{
                                        issue.originatingReport.reference
                                    }}</template
                                ></span
                            >
                        </p>
                    </div>

                    <div v-if="issue.azureBoard" class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('azureSync.board') }}
                        </Label>
                        <Select
                            v-if="(azureBoardOptions ?? []).length > 1"
                            v-model="azureBoard"
                        >
                            <SelectTrigger
                                id="issue-azure-board"
                                class="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="board in azureBoardOptions"
                                    :key="board"
                                    :value="board"
                                >
                                    {{ board }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <p v-else class="text-sm">{{ issue.azureBoard }}</p>
                    </div>

                    <div v-if="issue.externalReporter" class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.externalReporter') }}
                        </Label>
                        <p class="inline-flex items-center gap-1.5 text-sm">
                            <Bot
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate">{{
                                issue.externalReporter
                            }}</span>
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ $t('issue.externalReporterHint') }}
                        </p>
                    </div>

                    <div v-if="issue.template" class="grid gap-1.5">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.template') }}
                        </Label>
                        <p class="inline-flex items-center gap-1.5 text-sm">
                            <FileText
                                class="size-4 shrink-0 text-muted-foreground"
                            />
                            <span class="truncate">{{
                                issue.template.name
                            }}</span>
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <Label class="text-xs text-muted-foreground">
                            {{ $t('issue.development') }}
                        </Label>

                        <a
                            v-if="issue.branchUrl"
                            :href="issue.branchUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
                        >
                            <GitBranch class="size-4 shrink-0" />
                            <span class="truncate font-mono text-xs">
                                {{ issue.branchName }}
                            </span>
                        </a>
                        <code
                            v-else
                            class="truncate rounded-md bg-muted px-2 py-1.5 font-mono text-xs text-muted-foreground"
                        >
                            {{ issue.branchName }}
                        </code>

                        <a
                            v-if="issue.commitsUrl"
                            :href="issue.commitsUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground"
                        >
                            <GitCommit class="size-4 shrink-0" />
                            {{ $t('issue.commits') }}
                        </a>

                        <PullRequestList
                            :pull-requests="issue.pullRequests"
                            :legacy-url="issue.githubPrUrl"
                        />

                        <AgentRunList :runs="issue.agentRuns" />
                    </div>
                </aside>
            </div>
        </TabsContent>

        <TabsContent v-if="aiAvailable" value="ai">
            <div class="mx-auto grid w-full max-w-6xl gap-4 p-4 lg:p-6">
                <AgentProgress
                    v-if="building !== null"
                    :key="building.url"
                    :identifier="issue.identifier"
                    :run="building"
                />
                <div
                    class="grid items-start gap-4 lg:grid-cols-[minmax(0,18rem)_minmax(0,1fr)]"
                >
                    <div class="grid content-start gap-4">
                        <ReadinessStatus
                            v-if="showReadiness"
                            :identifier="issue.identifier"
                            :readiness="readiness ?? null"
                            :can-check="canCheckReadiness ?? false"
                            :blockers="openBlockers(issue.links)"
                            :description="form.description"
                            :locked="building !== null"
                            @improved="
                                (text) =>
                                    replaceDescription(
                                        text,
                                        'before_improve',
                                        true,
                                    )
                            "
                        />
                        <AgentPanel
                            v-if="showAgent && agentRepository"
                            :identifier="issue.identifier"
                            :repository="agentRepository"
                            :repositories="
                                agentRepositories ?? [agentRepository]
                            "
                            :readiness="readiness ?? null"
                            :can-draft="canCheckReadiness ?? false"
                            :blockers="openBlockers(issue.links)"
                            :busy="building !== null"
                        />
                    </div>
                    <ChatThread
                        v-if="showReadiness"
                        :identifier="issue.identifier"
                        :items="chat ?? []"
                        :readiness="readiness ?? null"
                        :can-chat="canCheckReadiness ?? false"
                        :locked="building !== null"
                        :answering="answering"
                        :answer-error="answerError"
                        :can-split="
                            form.description.trim() !== '' &&
                            form.technical.trim() === ''
                        "
                        @answered="addGapAnswers"
                        @answered-old="addAnswers"
                    />
                </div>
            </div>
        </TabsContent>
    </Tabs>

    <Dialog v-model:open="archiveOpen">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>
                    {{
                        $t('issue.archiveTitle', {
                            identifier: issue.identifier,
                        })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{ $t('issue.archiveDialogBody') }}
                </DialogDescription>
            </DialogHeader>

            <div class="grid gap-2">
                <Label for="archive-reason">
                    {{ $t('issue.archiveReason') }}
                    <span class="text-muted-foreground">
                        {{ $t('issue.optional') }}
                    </span>
                </Label>
                <AutoTextarea
                    id="archive-reason"
                    v-model="archiveReason"
                    rows="2"
                    :placeholder="$t('issue.archiveReasonExample')"
                    class="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                />
            </div>

            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">
                        {{ $t('common.cancel') }}
                    </Button>
                </DialogClose>
                <Button type="button" @click="archiveIssue">
                    {{ $t('issue.archive') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
