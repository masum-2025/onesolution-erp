<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { NotebookPen } from 'lucide-vue-next';
import { CountInput, DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { homeworkApi } from '../api';
import { useLecturesSetup } from '../setup';
import { addDays } from '../lib';
import ClassPicker from './ClassPicker.vue';

/**
 * Giving homework (or changing it): the section and subject (only the
 * ones the person teaches), the day given and the due day, a title, the
 * questions and full marks (empty: no marks). Files are added on the
 * homework itself. Saved as a draft; publishing is its own step.
 */
const props = defineProps({
    open: Boolean,
    homework: { type: Object, default: null },
    start: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = homeworkApi(currentOrganization().id);
const setup = useLecturesSetup();

const form = reactive({ section_id: '', subject_id: '', given_on: '', due_on: '', title: '', body: '', full_marks: null });
const errors = ref({});
const busy = ref(false);
let opId = '';

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    const homework = props.homework;
    Object.assign(form, homework
        ? { section_id: homework.section_id, subject_id: homework.subject_id, given_on: homework.given_on, due_on: homework.due_on, title: homework.title, body: homework.body ?? '', full_marks: homework.full_marks }
        : { section_id: props.start.section_id ?? '', subject_id: props.start.subject_id ?? '', given_on: setup.today.value, due_on: addDays(setup.today.value, 2), title: '', body: '', full_marks: null });
});

const dueBad = computed(() => form.given_on && form.due_on && form.due_on < form.given_on);
const ready = computed(() => form.section_id && form.subject_id && form.given_on && form.due_on && !dueBad.value && form.title.trim().length >= 3);

async function save() {
    busy.value = true;
    errors.value = {};
    const body = { title: form.title.trim(), body: form.body.trim() || null, given_on: form.given_on, due_on: form.due_on, full_marks: form.full_marks || null };
    try {
        const { data } = props.homework
            ? await api.update(props.homework.id, { ...body, base_version: props.homework.version })
            : await api.create({ ...body, section_id: form.section_id, subject_id: form.subject_id, op_id: opId });
        toast.success(t(props.homework ? 'education_lectures.homework.changed' : 'education_lectures.homework.saved'));
        emit('saved', data);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('education_lectures.conflict'));
            emit('conflict');
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="NotebookPen" :title="homework ? t('education_lectures.homework.edit_title') : t('education_lectures.homework.new')" :description="t('education_lectures.homework.dialog_text')" @close="emit('close')">
        <p v-if="!homework && !setup.postable.value.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('education_lectures.dialog.nothing_to_post') }}</p>
        <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <ClassPicker v-model:section="form.section_id" v-model:subject="form.subject_id" :locked="!!homework" :errors="errors" />
            <AppField v-slot="{ id }" :label="t('education_lectures.homework.given_on')" :error="errors.given_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.given_on" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.homework.due_on')" :error="(dueBad ? t('education_lectures.homework.due_before') : null) ?? errors.due_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.due_on" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.fields.title')" :error="errors.title?.[0] ?? null">
                <input :id="id" v-model="form.title" class="field-input" maxlength="150" required :placeholder="t('education_lectures.homework.title_hint')" />
            </AppField>
            <AppField v-slot="{ id, describedby }" :label="t('education_lectures.homework.full_marks')" :hint="t('education_lectures.homework.full_marks_hint')" :error="errors.full_marks?.[0] ?? null" optional>
                <CountInput :id="id" v-model="form.full_marks" :min="1" :max="1000" :aria-describedby="describedby" />
            </AppField>
            <AppField v-slot="{ id, describedby }" class="sm:col-span-2" :label="t('education_lectures.homework.body')" :hint="t('education_lectures.homework.body_hint')" :error="errors.body?.[0] ?? null" optional>
                <textarea :id="id" v-model="form.body" class="field-input min-h-32" maxlength="10000" :aria-describedby="describedby" />
            </AppField>
            <p v-if="!homework" class="text-[12.5px] text-muted sm:col-span-2">{{ t('education_lectures.homework.files_after') }}</p>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton v-if="homework || setup.postable.value.length" variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ homework ? t('education_lectures.dialog.change') : t('education_lectures.dialog.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
