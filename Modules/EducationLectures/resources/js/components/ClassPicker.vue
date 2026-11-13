<script setup>
import { computed, watch } from 'vue';
import AppField from '@/components/AppField.vue';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { useLecturesSetup } from '../setup';

/**
 * The section and subject of a lecture, homework or live class in its
 * dialog: new ones offer only what the person teaches (first section, and
 * the subject when there is one); a saved one shows them fixed.
 */
const section = defineModel('section', { type: String, default: '' });
const subject = defineModel('subject', { type: String, default: '' });
const props = defineProps({
    locked: Boolean,
    errors: { type: Object, default: () => ({}) },
});
const setup = useLecturesSetup();

const sections = computed(() => (props.locked ? setup.sections.value : setup.postable.value));
const subjects = computed(() => sections.value.find((item) => item.id === section.value)?.subjects ?? []);

// A new one: a section the person teaches in, and its only subject.
watch([() => props.locked, sections], () => {
    if (props.locked) return;
    if (!sections.value.some((item) => item.id === section.value)) section.value = sections.value[0]?.id ?? '';
}, { immediate: true });
watch(section, () => {
    if (props.locked || subjects.value.some((item) => item.id === subject.value)) return;
    subject.value = subjects.value.length === 1 ? subjects.value[0].id : '';
}, { immediate: true });
</script>

<template>
    <AppField v-slot="{ id }" :label="t('education_lectures.fields.section')" :error="errors.section_id?.[0] ?? null">
        <select :id="id" v-model="section" class="field-input" :disabled="locked">
            <option v-for="item in sections" :key="item.id" :value="item.id">{{ textIn(item.level) }} · {{ item.name }}</option>
        </select>
    </AppField>
    <AppField v-slot="{ id }" :label="t('education_lectures.fields.subject')" :error="errors.subject_id?.[0] ?? null">
        <select :id="id" v-model="subject" class="field-input" :disabled="locked">
            <option value="" disabled>{{ t('education_lectures.fields.subject_pick') }}</option>
            <option v-for="item in subjects" :key="item.id" :value="item.id">{{ textIn(item.name) }} ({{ item.code }})</option>
        </select>
    </AppField>
</template>
