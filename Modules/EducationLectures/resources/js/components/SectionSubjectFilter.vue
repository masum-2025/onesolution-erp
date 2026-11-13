<script setup>
import { computed } from 'vue';
import AppField from '@/components/AppField.vue';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { useLecturesSetup } from '../setup';

/** The section and subject pickers above a staff list (the sections the person may see). */
const section = defineModel('section', { type: String, default: '' });
const subject = defineModel('subject', { type: String, default: '' });
const setup = useLecturesSetup();
const subjects = computed(() => setup.sections.value.find((item) => item.id === section.value)?.subjects ?? []);
</script>

<template>
    <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:w-2/3">
        <AppField v-slot="{ id }" :label="t('education_lectures.fields.section')" sr-only-label>
            <select :id="id" v-model="section" class="field-input">
                <option value="">{{ t('education_lectures.filters.all_sections') }}</option>
                <option v-for="item in setup.sections.value" :key="item.id" :value="item.id">{{ textIn(item.level) }} · {{ item.name }}</option>
            </select>
        </AppField>
        <AppField v-slot="{ id }" :label="t('education_lectures.fields.subject')" sr-only-label>
            <select :id="id" v-model="subject" class="field-input" :disabled="!section">
                <option value="">{{ t('education_lectures.filters.all_subjects') }}</option>
                <option v-for="item in subjects" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
            </select>
        </AppField>
    </div>
</template>
