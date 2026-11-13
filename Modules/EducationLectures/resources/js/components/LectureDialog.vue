<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { BookOpen } from 'lucide-vue-next';
import { DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { lecturesApi } from '../api';
import { useLecturesSetup } from '../setup';
import { looksLikeVideo } from '../lib';
import ClassPicker from './ClassPicker.vue';

/**
 * Posting a lecture (or changing one): the section and subject (only the
 * ones the person teaches), the day, a title, the text and a video link.
 * Files are added on the lecture itself once it exists. Saved as a draft;
 * publishing is its own step.
 */
const props = defineProps({
    open: Boolean,
    // The lecture to change; null to post a new one.
    lecture: { type: Object, default: null },
    // A section and subject to start with (from the list's filter).
    start: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = lecturesApi(currentOrganization().id);
const setup = useLecturesSetup();

const form = reactive({ section_id: '', subject_id: '', lesson_on: '', title: '', body: '', video_url: '' });
const errors = ref({});
const busy = ref(false);
let opId = '';

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = crypto.randomUUID?.() ?? `${Date.now()}-${Math.random()}`;
    const lecture = props.lecture;
    // ClassPicker keeps the section and subject to ones the person teaches.
    Object.assign(form, lecture
        ? { section_id: lecture.section_id, subject_id: lecture.subject_id, lesson_on: lecture.lesson_on, title: lecture.title, body: lecture.body ?? '', video_url: lecture.video_url ?? '' }
        : { section_id: props.start.section_id ?? '', subject_id: props.start.subject_id ?? '', lesson_on: setup.today.value, title: '', body: '', video_url: '' });
});

const videoBad = computed(() => !looksLikeVideo(form.video_url.trim()));
const ready = computed(() => form.section_id && form.subject_id && form.lesson_on && form.title.trim().length >= 3 && !videoBad.value);

async function save() {
    busy.value = true;
    errors.value = {};
    const body = { lesson_on: form.lesson_on, title: form.title.trim(), body: form.body.trim() || null, video_url: form.video_url.trim() || null };
    try {
        const { data } = props.lecture
            ? await api.update(props.lecture.id, { ...body, base_version: props.lecture.version })
            : await api.create({ ...body, section_id: form.section_id, subject_id: form.subject_id, op_id: opId });
        toast.success(t(props.lecture ? 'education_lectures.dialog.changed' : 'education_lectures.dialog.saved'));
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
    <AppDialog :open="open" size="lg" :icon="BookOpen" :title="lecture ? t('education_lectures.dialog.edit_title') : t('education_lectures.dialog.title')" :description="t('education_lectures.dialog.text')" @close="emit('close')">
        <p v-if="!lecture && !setup.postable.value.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('education_lectures.dialog.nothing_to_post') }}</p>
        <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <ClassPicker v-model:section="form.section_id" v-model:subject="form.subject_id" :locked="!!lecture" :errors="errors" />
            <AppField v-slot="{ id }" :label="t('education_lectures.fields.lesson_on')" :error="errors.lesson_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.lesson_on" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.fields.title')" :error="errors.title?.[0] ?? null">
                <input :id="id" v-model="form.title" class="field-input" maxlength="150" required :placeholder="t('education_lectures.fields.title_hint')" />
            </AppField>
            <AppField v-slot="{ id, describedby }" class="sm:col-span-2" :label="t('education_lectures.fields.body')" :hint="t('education_lectures.fields.body_hint')" :error="errors.body?.[0] ?? null" optional>
                <textarea :id="id" v-model="form.body" class="field-input min-h-36" maxlength="10000" :aria-describedby="describedby" />
            </AppField>
            <AppField
                v-slot="{ id, describedby }"
                class="sm:col-span-2"
                :label="t('education_lectures.fields.video_url')"
                :hint="(setup.rules.value.video_sites ?? []).length ? t('education_lectures.fields.video_hint', { sites: setup.rules.value.video_sites.map((site) => t(`education_lectures.sites.${site}`)).join(', ') }) : t('education_lectures.fields.video_off')"
                :error="(videoBad ? t('education_lectures.fields.video_https') : null) ?? errors.video_url?.[0] ?? null"
                optional
            >
                <input :id="id" v-model="form.video_url" type="url" inputmode="url" class="field-input" dir="ltr" maxlength="500" placeholder="https://" :aria-describedby="describedby" :disabled="!(setup.rules.value.video_sites ?? []).length" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton v-if="lecture || setup.postable.value.length" variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ lecture ? t('education_lectures.dialog.change') : t('education_lectures.dialog.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
