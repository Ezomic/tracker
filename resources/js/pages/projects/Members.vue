<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { UserPlus } from '@lucide/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { getInitials } from '@/composables/useInitials';
import { index as projectsIndex } from '@/routes/projects';
import { store as invite } from '@/routes/projects/invitations';
import { destroy, store, update } from '@/routes/projects/members';
import type { AssignableMember, ProjectLevel, ProjectMember } from '@/types';

const props = defineProps<{
    project: { key: string; name: string };
    members: ProjectMember[];
    assignable: AssignableMember[];
    canManage: boolean;
    canInvite: boolean;
    currentUserId: number;
}>();

const { t } = useI18n();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Projects', href: projectsIndex() }],
    },
});

const addOpen = ref(false);
const addUserId = ref<string>('');
const addEmail = ref('');
const addLevel = ref<ProjectLevel>('write');
const addError = ref<string | null>(null);
const removing = ref<ProjectMember | null>(null);

const hasAssignable = computed(() => props.assignable.length > 0);
const canAdd = computed(() => hasAssignable.value || props.canInvite);

function add() {
    const byEmail = addEmail.value.trim() !== '';

    if (!byEmail && addUserId.value === '') {
        addError.value = t(
            props.canInvite ? 'members.pickOrInvite' : 'members.pickSomeone',
        );

        return;
    }

    router.post(
        byEmail
            ? invite({ project: props.project.key }).url
            : store({ project: props.project.key }).url,
        byEmail
            ? { email: addEmail.value.trim(), level: addLevel.value }
            : { user_id: Number(addUserId.value), level: addLevel.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                addOpen.value = false;
                addUserId.value = '';
                addEmail.value = '';
                addLevel.value = 'write';
                addError.value = null;
            },
            onError: (errors) => {
                addError.value =
                    errors.email ?? errors.user_id ?? errors.level ?? null;
            },
        },
    );
}

function changeLevel(member: ProjectMember, level: string) {
    if (level === member.level) {
        return;
    }

    router.patch(
        update({ project: props.project.key, user: member.id }).url,
        { level },
        { preserveScroll: true },
    );
}

function toggleRestricted(member: ProjectMember, value: boolean) {
    router.patch(
        update({ project: props.project.key, user: member.id }).url,
        { level: member.level, own_issues_only: value },
        { preserveScroll: true },
    );
}

function remove() {
    if (removing.value === null) {
        return;
    }

    router.delete(
        destroy({ project: props.project.key, user: removing.value.id }).url,
        {
            preserveScroll: true,
            onFinish: () => {
                removing.value = null;
            },
        },
    );
}

const canManageMember = (member: ProjectMember) =>
    props.canManage && member.id !== props.currentUserId;
</script>

<template>
    <Head :title="$t('members.title', { project: project.name })" />

    <div class="flex flex-col gap-4 p-4">
        <div class="flex items-start justify-between gap-4">
            <Heading
                variant="small"
                :title="$t('members.title', { project: project.name })"
                :description="$t('members.description')"
            />

            <Dialog v-if="canManage" v-model:open="addOpen">
                <DialogTrigger as-child>
                    <Button
                        size="sm"
                        class="shrink-0"
                        :disabled="!canAdd"
                        :title="canAdd ? undefined : $t('members.nobodyToAdd')"
                    >
                        <UserPlus />
                        {{ $t('members.addMember') }}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{{
                            $t('members.addToProject', {
                                project: project.name,
                            })
                        }}</DialogTitle>
                        <DialogDescription>
                            {{
                                $t(
                                    canInvite
                                        ? 'members.addOrInviteDescription'
                                        : 'members.addDescription',
                                )
                            }}
                            <span v-if="!canInvite" class="font-medium">{{
                                $t('members.settingsMembers')
                            }}</span>
                        </DialogDescription>
                    </DialogHeader>

                    <div class="space-y-6">
                        <div v-if="hasAssignable" class="grid gap-2">
                            <Label>{{ $t('members.member') }}</Label>
                            <Select
                                v-model="addUserId"
                                :disabled="addEmail.trim() !== ''"
                            >
                                <SelectTrigger class="w-full">
                                    <SelectValue
                                        :placeholder="
                                            $t('members.selectMember')
                                        "
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="candidate in assignable"
                                        :key="candidate.id"
                                        :value="String(candidate.id)"
                                    >
                                        {{ candidate.name }} ({{
                                            candidate.email
                                        }})
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div v-if="canInvite" class="grid gap-2">
                            <Label for="invite-email">{{
                                $t(
                                    hasAssignable
                                        ? 'members.orInviteByEmail'
                                        : 'members.inviteByEmail',
                                )
                            }}</Label>
                            <Input
                                id="invite-email"
                                v-model="addEmail"
                                type="email"
                                autocomplete="off"
                                :placeholder="$t('members.emailPlaceholder')"
                                data-test="project-invite-email"
                            />
                            <p class="text-xs text-muted-foreground">
                                {{ $t('members.inviteHelp') }}
                            </p>
                        </div>

                        <InputError :message="addError ?? undefined" />

                        <div class="grid gap-2">
                            <Label>{{ $t('members.level') }}</Label>
                            <Select v-model="addLevel">
                                <SelectTrigger class="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="admin">{{
                                        $t('level.admin')
                                    }}</SelectItem>
                                    <SelectItem value="write">{{
                                        $t('level.write')
                                    }}</SelectItem>
                                    <SelectItem value="read">{{
                                        $t('level.read')
                                    }}</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <DialogFooter class="gap-2">
                        <DialogClose as-child>
                            <Button variant="secondary">{{
                                $t('common.cancel')
                            }}</Button>
                        </DialogClose>
                        <Button type="button" @click="add">{{
                            $t('members.addMember')
                        }}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>

        <div
            class="overflow-hidden rounded-xl border border-sidebar-border/70 dark:border-sidebar-border"
        >
            <div
                v-for="member in members"
                :key="member.id"
                class="flex items-center gap-3 border-t border-sidebar-border/70 px-4 py-3 first:border-t-0 dark:border-sidebar-border"
            >
                <Avatar class="size-8 shrink-0">
                    <AvatarFallback class="text-xs">
                        {{ getInitials(member.name) }}
                    </AvatarFallback>
                </Avatar>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium">
                        {{ member.name }}
                        <span
                            v-if="member.id === currentUserId"
                            class="text-muted-foreground"
                        >
                            ({{ $t('members.you') }})
                        </span>
                    </p>
                    <p class="truncate text-xs text-muted-foreground">
                        {{ member.email }}
                    </p>
                </div>

                <template v-if="canManageMember(member)">
                    <label
                        v-if="member.level !== 'read'"
                        class="flex items-center gap-2 text-xs text-muted-foreground"
                        :title="
                            member.ownIssuesOnly
                                ? $t('members.onlyOwnIssuesOn')
                                : $t('members.onlyOwnIssuesOff')
                        "
                    >
                        <Switch
                            :model-value="member.ownIssuesOnly"
                            @update:model-value="
                                (value) => toggleRestricted(member, value)
                            "
                        />
                        {{ $t('members.onlyOwnIssues') }}
                    </label>
                    <Select
                        :model-value="member.level"
                        @update:model-value="
                            (value) => changeLevel(member, value as string)
                        "
                    >
                        <SelectTrigger class="w-32">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="admin">{{
                                $t('level.admin')
                            }}</SelectItem>
                            <SelectItem value="write">{{
                                $t('level.write')
                            }}</SelectItem>
                            <SelectItem value="read">{{
                                $t('level.read')
                            }}</SelectItem>
                        </SelectContent>
                    </Select>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="text-destructive hover:text-destructive"
                        @click="removing = member"
                    >
                        {{ $t('members.remove') }}
                    </Button>
                </template>
                <Badge v-else variant="secondary" class="shrink-0">
                    {{ $t(`level.${member.level}`) }}
                </Badge>
            </div>
        </div>
    </div>

    <Dialog
        :open="removing !== null"
        @update:open="(open) => !open && (removing = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ $t('members.removeMember') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t('members.removeConfirm', {
                            name: removing?.name,
                            project: project.name,
                        })
                    }}
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">{{
                        $t('common.cancel')
                    }}</Button>
                </DialogClose>
                <Button variant="destructive" @click="remove">{{
                    $t('members.remove')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
