<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { edit, update } from '@/routes/organization';

const props = defineProps<{
    organization: {
        name: string;
        aiDraftingEnabled: boolean;
        /** The last four characters of the organization's own key, or null without one. */
        anthropicKeyEnding: string | null;
        /** Claude runs on the server's key, so no key of its own is needed. */
        usesServerKey: boolean;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Organization',
                href: edit(),
            },
        ],
    },
});

const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const key = ref('');
const saving = ref(false);

function send(
    data: Record<string, boolean | string | null>,
    onSuccess?: () => void,
) {
    router.patch(update().url, data, {
        preserveScroll: true,
        onStart: () => {
            saving.value = true;
        },
        onSuccess,
        onFinish: () => {
            saving.value = false;
        },
    });
}

function toggleDrafting(value: boolean) {
    send({ ai_drafting_enabled: value });
}

function saveKey() {
    send({ anthropic_api_key: key.value.trim() }, () => {
        key.value = '';
    });
}

function removeKey() {
    send({ anthropic_api_key: null });
}
</script>

<template>
    <Head :title="$t('organizationSettings.title')" />

    <h1 class="sr-only">{{ $t('organizationSettings.title') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('organizationSettings.title')"
            :description="
                $t('organizationSettings.description', {
                    name: props.organization.name,
                })
            "
        />

        <div class="grid gap-3">
            <div class="grid gap-1">
                <Label for="anthropic-key">{{
                    $t('organizationSettings.anthropicKey')
                }}</Label>
                <p class="text-sm text-muted-foreground">
                    {{
                        organization.usesServerKey
                            ? $t('organizationSettings.anthropicKeyServer')
                            : $t('organizationSettings.anthropicKeyHelp')
                    }}
                </p>
                <p
                    v-if="organization.anthropicKeyEnding"
                    class="text-sm"
                    data-test="anthropic-key-ending"
                >
                    {{
                        $t('organizationSettings.anthropicKeyEnding', {
                            ending: organization.anthropicKeyEnding,
                        })
                    }}
                </p>
            </div>
            <form class="flex items-start gap-2" @submit.prevent="saveKey">
                <div class="grid flex-1 gap-1">
                    <Input
                        id="anthropic-key"
                        v-model="key"
                        type="password"
                        autocomplete="off"
                        placeholder="sk-ant-…"
                    />
                    <InputError :message="errors.anthropic_api_key" />
                </div>
                <Button type="submit" :disabled="saving || key.trim() === ''">
                    {{
                        organization.anthropicKeyEnding
                            ? $t('organizationSettings.replaceKey')
                            : $t('organizationSettings.saveKey')
                    }}
                </Button>
                <Button
                    v-if="organization.anthropicKeyEnding"
                    type="button"
                    variant="ghost"
                    :disabled="saving"
                    @click="removeKey"
                >
                    {{ $t('organizationSettings.removeKey') }}
                </Button>
            </form>
        </div>

        <div class="flex items-start gap-3">
            <Switch
                id="ai-drafting"
                :model-value="organization.aiDraftingEnabled"
                @update:model-value="toggleDrafting"
            />
            <div class="grid gap-1">
                <Label for="ai-drafting">{{
                    $t('organizationSettings.aiDrafting')
                }}</Label>
                <p class="text-sm text-muted-foreground">
                    {{ $t('organizationSettings.aiDraftingHelp') }}
                </p>
                <InputError :message="errors.ai_drafting_enabled" />
            </div>
        </div>
    </div>
</template>
