<script setup>
import { computed, ref, watch } from 'vue';
import { ListPlus } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, wholeNumber } from '@/ui';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { MAX_TITLES, splitTitles } from '../lib';

/**
 * Adds several lessons (or topics of one lesson) at once: one title per
 * line, so a whole contents page can be pasted. Topics may say how many
 * periods each takes. Emits save(titles, periods); the page sends it.
 */
const props = defineProps({
    open: Boolean,
    kind: { type: String, default: 'lessons' }, // lessons | topics
    lessonTitle: { type: String, default: '' },
    saving: Boolean,
    error: { type: String, default: '' },
});
const emit = defineEmits(['close', 'save']);
const text = ref('');
const periods = ref('');
const titles = computed(() => splitTitles(text.value));
const tooMany = computed(() => String(text.value).split(/\r?\n/).filter((line) => line.trim()).length > MAX_TITLES);
watch(() => props.open, (open) => {
    if (open) {
        text.value = '';
        periods.value = '';
    }
});

function save() {
    if (!titles.value.length) return;
    const count = periods.value === '' ? null : wholeNumber(periods.value);
    emit('save', titles.value, count);
}
</script>

<template>
    <AppDialog
        :open="open"
        :icon="ListPlus"
        :title="kind === 'topics' ? t('lesson_plans.syllabus.add_topics_title', { lesson: lessonTitle }) : t('lesson_plans.syllabus.add_lessons_title')"
        :description="t('lesson_plans.syllabus.add_text', { max: formatNumber(MAX_TITLES) })"
        @close="emit('close')"
    >
        <form id="lesson-plans-titles" class="space-y-4" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="kind === 'topics' ? t('lesson_plans.fields.topics') : t('lesson_plans.fields.lessons')" :hint="t('lesson_plans.syllabus.one_per_line')" :error="error">
                <textarea :id="id" v-model="text" class="field-input" rows="7" autofocus :placeholder="kind === 'topics' ? t('lesson_plans.syllabus.topics_example') : t('lesson_plans.syllabus.lessons_example')" />
            </AppField>
            <p class="text-[12.5px]" :class="tooMany ? 'text-warn' : 'text-muted'">
                {{ tooMany ? t('lesson_plans.syllabus.too_many', { max: formatNumber(MAX_TITLES) }) : t('lesson_plans.syllabus.will_add', { n: formatNumber(titles.length) }) }}
            </p>
            <AppField v-if="kind === 'topics'" v-slot="{ id }" :label="t('lesson_plans.fields.periods')" :hint="t('lesson_plans.fields.periods_hint')" optional>
                <input :id="id" v-model="periods" class="field-input tabular w-28" inputmode="numeric" maxlength="3" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('lesson_plans.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="lesson-plans-titles" variant="primary" :loading="saving" :disabled="!titles.length">{{ t('lesson_plans.actions.add') }}</AppButton>
        </template>
    </AppDialog>
</template>
