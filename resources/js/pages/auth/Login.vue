<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Mail } from '@lucide/vue';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import { Button } from '@/components/ui/button';
import { create as createLoginCode } from '@/routes/login/code';
import { redirect as ssoRedirect } from '@/routes/sso';
import type { Integrations } from '@/types';

defineOptions({
    layout: (props: { integrations: Integrations }) => ({
        title: 'Log in to your account',
        description: props.integrations.sso
            ? 'Sign in with Thijssensoftware, an email code, or a passkey'
            : 'Sign in with an email code or a passkey',
    }),
});

defineProps<{
    status?: string;
    integrations: Integrations;
}>();
</script>

<template>
    <Head title="Log in" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-green-600"
    >
        {{ status }}
    </div>

    <div class="grid gap-2">
        <Button v-if="integrations.sso" class="w-full" as-child>
            <a :href="ssoRedirect().url">{{ $t('auth.signInWith') }}</a>
        </Button>

        <Button
            type="button"
            :variant="integrations.sso ? 'outline' : 'default'"
            class="w-full"
            as-child
        >
            <Link :href="createLoginCode()">
                <Mail class="h-4 w-4" />
                {{ $t('auth.logInWithCode') }}
            </Link>
        </Button>
    </div>

    <PasskeyVerify />
</template>
