<script setup lang="ts">
import { Check } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import type { ReadinessAnswer } from '@/lib/readinessAnswers';

const props = defineProps<{
    questions: string[];
    suggestions: string[];
    canAnswer: boolean;
}>();

const emit = defineEmits<{ answer: [answers: ReadinessAnswer[]] }>();

const answers = ref<string[]>([]);
const accepted = ref<boolean[]>([]);
// Once added, these answers are in the ticket: adding them again would
// duplicate them, so wait for the check that follows.
const sent = ref(false);

// A new check brings new questions: start over from its suggestions.
watch(
    () => [props.questions, props.suggestions],
    () => {
        answers.value = props.questions.map(
            (_, index) => props.suggestions[index] ?? '',
        );
        accepted.value = props.questions.map(() => false);
        sent.value = false;
    },
    { immediate: true },
);

function add(): void {
    if (sent.value || chosen.value.length === 0) {
        return;
    }

    sent.value = true;
    emit('answer', chosen.value);
}

const chosen = computed<ReadinessAnswer[]>(() =>
    props.questions
        .map((question, index) => ({
            question,
            answer: (answers.value[index] ?? '').trim(),
            accepted: accepted.value[index] ?? false,
        }))
        .filter((item) => item.accepted && item.answer !== '')
        .map(({ question, answer }) => ({ question, answer })),
);

function toggle(index: number): void {
    accepted.value[index] = !accepted.value[index];
}
</script>

<template>
    <ol class="grid gap-3">
        <li
            v-for="(question, index) in questions"
            :key="`${index}-${question}`"
            class="grid gap-1.5"
        >
            <p class="text-sm">{{ question }}</p>
            <template v-if="canAnswer">
                <textarea
                    v-model="answers[index]"
                    rows="2"
                    :aria-label="$t('readiness.suggested')"
                    :placeholder="$t('readiness.answerPlaceholder')"
                    class="flex w-full rounded-md border border-input bg-transparent px-2.5 py-1.5 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                />
                <Button
                    size="sm"
                    :variant="accepted[index] ? 'secondary' : 'outline'"
                    class="justify-self-start"
                    :aria-pressed="accepted[index]"
                    :disabled="(answers[index] ?? '').trim() === ''"
                    @click="toggle(index)"
                >
                    <Check v-if="accepted[index]" class="size-3.5" />
                    {{
                        accepted[index]
                            ? $t('readiness.accepted')
                            : $t('readiness.accept')
                    }}
                </Button>
            </template>
            <p
                v-else-if="suggestions[index]"
                class="text-sm text-muted-foreground"
            >
                {{ $t('readiness.suggested') }}: {{ suggestions[index] }}
            </p>
        </li>
    </ol>
    <p v-if="canAnswer && sent" class="text-xs text-muted-foreground">
        {{ $t('readiness.answersAdded') }}
    </p>
    <Button
        v-else-if="canAnswer && chosen.length > 0"
        size="sm"
        class="justify-self-start"
        @click="add"
    >
        {{ $t('readiness.addAnswers', chosen.length) }}
    </Button>
</template>
