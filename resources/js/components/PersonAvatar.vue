<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { getInitials } from '@/composables/useInitials';
import type { Person } from '@/lib/issuePeople';
import { cn } from '@/lib/utils';

// Initials for a member, or for a name typed in for someone with no account
// here; the latter gets a dashed ring so the two can be told apart.
defineProps<{
    person: Person;
    class?: HTMLAttributes['class'];
    textClass?: HTMLAttributes['class'];
}>();
</script>

<template>
    <Avatar
        :class="
            cn(
                'size-6 shrink-0',
                person.external &&
                    'border border-dashed border-muted-foreground/60',
                $props.class,
            )
        "
        :title="
            person.external
                ? $t('issue.noAccountName', { name: person.name })
                : person.name
        "
    >
        <AvatarFallback
            :class="
                cn(
                    'text-[10px]',
                    person.external && 'bg-transparent',
                    textClass,
                )
            "
        >
            {{ getInitials(person.name) }}
        </AvatarFallback>
    </Avatar>
</template>
