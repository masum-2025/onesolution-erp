<script setup>
import { reactive, watch } from 'vue';
import { Pencil } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, wholeNumber } from '@/ui';
import { t } from '@/lib/i18n';

/**
 * Changes one lesson or topic: its title, a note and (a topic) its periods.
 * Emits save(changes); the page sends it with the version it read.
 */
const props = defineProps({
    open: Boolean,
    kind: { type: String, default: 'lesson' }, // lesson | topic
    item: { type: Object, default: null },
    saving: Boolean,
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'save']);
const form = reactive({ title: '', note: '', periods: '' });
watch(() => props.open, (open) => {
    if (open && props.item) {
        Object.assign(form, { title: props.item.title ?? '', note: props.item.note ?? '', periods: props.item.periods ? String(props.item.periods) : '' });
    }
});
const err = (field) => props.errors?.[field]?.[0];

function save() {
    const changes = { title: form.title.trim(), note: form.note.trim() || null };
    if (props.kind === 'topic') changes.periods = form.periods === '' ? null : wholeNumber(form.periods);
    emit('save', changes);
}
</script>

<template>
    <AppDialog :open="open" :icon="Pencil" :title="kind === 'topic' ? t('lesson_plans.syllabus.edit_topic') : t('lesson_plans.syllabus.edit_lesson')" @close="emit('close')">
        <form id="lesson-plans-item" class="space-y-4" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.title')" :error="err('title')">
                <input :id="id" v-model="form.title" class="field-input" maxlength="200" required autofocus />
            </AppField>
            <AppField v-if="kind === 'topic'" v-slot="{ id }" :label="t('lesson_plans.fields.periods')" :hint="t('lesson_plans.fields.periods_hint')" :error="err('periods')" optional>
                <input :id="id" v-model="form.periods" class="field-input tabular w-28" inputmode="numeric" maxlength="3" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.note')" :error="err('note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input" rows="3" maxlength="2000" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('lesson_plans.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="lesson-plans-item" variant="primary" :loading="saving">{{ t('lesson_plans.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
