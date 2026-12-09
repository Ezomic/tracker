<script setup lang="ts">
import { Check, ChevronDown, UserPen } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PersonAvatar from '@/components/PersonAvatar.vue';
import PriorityBars from '@/components/PriorityBars.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { getInitials } from '@/composables/useInitials';
import { BY_NAME, UNASSIGNED } from '@/lib/issuePeople';
import type { Person } from '@/lib/issuePeople';
import type { Issue, IssueUser } from '@/types';

const status = defineModel<Issue['status']>('status', { required: true });
const priority = defineModel<Issue['priority']>('priority', { required: true });
const type = defineModel<Issue['type']>('type', { required: true });
// A member's id, UNASSIGNED, or BY_NAME for someone with no account here,
// whose name is then in assigneeName.
const assigneeId = defineModel<string>('assigneeId', { required: true });
const assigneeName = defineModel<string>('assigneeName', { default: '' });

const props = defineProps<{
    members: IssueUser[];
}>();

const { t } = useI18n();

const statuses: Issue['status'][] = [
    'backlog',
    'in_progress',
    'in_review',
    'done',
];
const priorities: Issue['priority'][] = [
    'none',
    'low',
    'medium',
    'high',
    'urgent',
];
const types: Issue['type'][] = ['feature', 'fix'];

const statusDot: Record<Issue['status'], string> = {
    backlog: 'bg-muted-foreground/50',
    in_progress: 'bg-primary',
    in_review: 'bg-sky-500',
    done: 'bg-emerald-500',
};

const assignee = computed<Person | null>(() => {
    if (assigneeId.value === BY_NAME) {
        return assigneeName.value.trim() === ''
            ? null
            : { name: assigneeName.value.trim(), external: true };
    }

    const member = props.members.find(
        (person) => String(person.id) === assigneeId.value,
    );

    return member ? { name: member.name, external: false } : null;
});

const nameInput = ref<InstanceType<typeof Input> | null>(null);
let focusName = false;

function typeName(): void {
    assigneeId.value = BY_NAME;
    focusName = true;
}

// The menu hands focus back to its trigger as it closes; after picking
// "someone else" it goes to the name field instead.
async function onAssigneeMenuClosed(event: Event): Promise<void> {
    if (!focusName) {
        return;
    }

    focusName = false;
    event.preventDefault();
    await nextTick();
    (nameInput.value?.$el as HTMLInputElement | undefined)?.focus();
}

const pill =
    'inline-flex h-7 items-center gap-1.5 rounded-full border border-border bg-card px-2.5 text-xs text-foreground transition-colors hover:bg-accent';
</script>

<template>
    <div class="flex flex-wrap items-center gap-1.5">
        <DropdownMenu>
            <DropdownMenuTrigger :class="pill">
                <span class="size-2 rounded-full" :class="statusDot[status]" />
                {{ t(`status.${status}`) }}
                <ChevronDown class="size-3 text-muted-foreground" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuItem
                    v-for="option in statuses"
                    :key="option"
                    @select="status = option"
                >
                    <span
                        class="size-2 rounded-full"
                        :class="statusDot[option]"
                    />
                    {{ t(`status.${option}`) }}
                    <Check v-if="option === status" class="ml-auto size-3.5" />
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>

        <DropdownMenu>
            <DropdownMenuTrigger :class="pill">
                <PriorityBars :priority="priority" />
                {{ t(`priority.${priority}`) }}
                <ChevronDown class="size-3 text-muted-foreground" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuItem
                    v-for="option in priorities"
                    :key="option"
                    @select="priority = option"
                >
                    <PriorityBars :priority="option" />
                    {{ t(`priority.${option}`) }}
                    <Check
                        v-if="option === priority"
                        class="ml-auto size-3.5"
                    />
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>

        <DropdownMenu>
            <DropdownMenuTrigger :class="pill">
                <PersonAvatar
                    v-if="assignee"
                    :person="assignee"
                    class="size-4"
                    text-class="text-[9px]"
                />
                {{ assignee?.name ?? t('issue.unassigned') }}
                <ChevronDown class="size-3 text-muted-foreground" />
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                @close-auto-focus="onAssigneeMenuClosed"
            >
                <DropdownMenuItem @select="assigneeId = UNASSIGNED">
                    {{ t('issue.unassigned') }}
                    <Check
                        v-if="assigneeId === UNASSIGNED"
                        class="ml-auto size-3.5"
                    />
                </DropdownMenuItem>
                <DropdownMenuItem
                    v-for="person in members"
                    :key="person.id"
                    @select="assigneeId = String(person.id)"
                >
                    <Avatar class="size-4">
                        <AvatarFallback class="text-[9px]">
                            {{ getInitials(person.name) }}
                        </AvatarFallback>
                    </Avatar>
                    {{ person.name }}
                    <Check
                        v-if="assigneeId === String(person.id)"
                        class="ml-auto size-3.5"
                    />
                </DropdownMenuItem>
                <DropdownMenuItem @select="typeName">
                    <UserPen class="size-4 text-muted-foreground" />
                    {{ t('issue.assigneeByName') }}
                    <Check
                        v-if="assigneeId === BY_NAME"
                        class="ml-auto size-3.5"
                    />
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>

        <Input
            v-if="assigneeId === BY_NAME"
            ref="nameInput"
            v-model="assigneeName"
            maxlength="255"
            :aria-label="t('issue.assigneeName')"
            :placeholder="t('issue.assigneeNamePlaceholder')"
            class="h-7 w-44 rounded-full px-2.5 text-xs"
        />

        <DropdownMenu>
            <DropdownMenuTrigger :class="pill">
                {{ t(`issueType.${type}`) }}
                <ChevronDown class="size-3 text-muted-foreground" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuItem
                    v-for="option in types"
                    :key="option"
                    @select="type = option"
                >
                    {{ t(`issueType.${option}`) }}
                    <Check v-if="option === type" class="ml-auto size-3.5" />
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </div>
</template>
