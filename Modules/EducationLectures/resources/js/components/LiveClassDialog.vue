<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Video } from 'lucide-vue-next';
import { DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { liveClassesApi } from '../api';
import { useLecturesSetup } from '../setup';
import { looksLikeVideo } from '../lib';
import ClassPicker from './ClassPicker.vue';

/**
 * Scheduling a live class (or changing it): the section and subject, the
 * day and the institution's clock times, and a plain meeting link from a
 * site the rules allow (Zoom, Meet, Jitsi, Teams), with an optional
 * meeting code and passcode. The server refuses a teacher or a section
 * in two classes at once.
 */
const props = defineProps({
    open: Boolean,
    liveClass: { type: Object, default: null },
    start: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = liveClassesApi(currentOrganization().id);
const setup = useLecturesSetup();

const form = reactive({ section_id: '', subject_id: '', class_on: '', starts: '', ends: '', title: '', join_url: '', meeting_code: '', passcode: '', note: '' });
const errors = ref({});
const busy = ref(false);
let opId = '';

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    const live = props.liveClass;
    Object.assign(form, live
        ? { section_id: live.section_id, subject_id: live.subject_id, class_on: live.class_on, starts: live.starts, ends: live.ends, title: live.title, join_url: live.join_url ?? '', meeting_code: live.meeting_code ?? '', passcode: live.passcode ?? '', note: live.note ?? '' }
        : { section_id: props.start.section_id ?? '', subject_id: props.start.subject_id ?? '', class_on: props.start.class_on ?? setup.today.value, starts: '10:00', ends: '10:45', title: '', join_url: '', meeting_code: '', passcode: '', note: '' });
});

const sites = computed(() => setup.rules.value.live_sites ?? []);
const linkBad = computed(() => form.join_url.trim() !== '' && !looksLikeVideo(form.join_url.trim()));
const timesBad = computed(() => form.starts && form.ends && form.ends <= form.starts);
const ready = computed(() => form.section_id && form.subject_id && form.class_on && form.starts && form.ends && !timesBad.value
    && form.title.trim().length >= 3 && form.join_url.trim() !== '' && !linkBad.value);

async function save() {
    busy.value = true;
    errors.value = {};
    const body = {
        title: form.title.trim(), class_on: form.class_on, starts: form.starts, ends: form.ends, join_url: form.join_url.trim(),
        meeting_code: form.meeting_code.trim() || null, passcode: form.passcode.trim() || null, note: form.note.trim() || null,
    };
    try {
        const { data } = props.liveClass
            ? await api.update(props.liveClass.id, { ...body, base_version: props.liveClass.version })
            : await api.create({ ...body, section_id: form.section_id, subject_id: form.subject_id, op_id: opId });
        toast.success(t(props.liveClass ? 'education_lectures.live.changed' : 'education_lectures.live.saved'));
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
    <AppDialog :open="open" size="lg" :icon="Video" :title="liveClass ? t('education_lectures.live.edit_title') : t('education_lectures.live.new')" :description="t('education_lectures.live.dialog_text')" @close="emit('close')">
        <p v-if="!liveClass && !setup.postable.value.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('education_lectures.dialog.nothing_to_post') }}</p>
        <p v-else-if="!sites.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('education_lectures.live.sites_off') }}</p>
        <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <ClassPicker v-model:section="form.section_id" v-model:subject="form.subject_id" :locked="!!liveClass" :errors="errors" />
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('education_lectures.fields.title')" :error="errors.title?.[0] ?? null">
                <input :id="id" v-model="form.title" class="field-input" maxlength="150" required :placeholder="t('education_lectures.live.title_hint')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.live.class_on')" :error="errors.class_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.class_on" required />
            </AppField>
            <div class="grid grid-cols-2 gap-3">
                <AppField v-slot="{ id }" :label="t('education_lectures.live.starts')" :error="errors.starts?.[0] ?? null">
                    <input :id="id" v-model="form.starts" type="time" class="field-input tabular" required />
                </AppField>
                <AppField v-slot="{ id }" :label="t('education_lectures.live.ends')" :error="(timesBad ? t('education_lectures.live.ends_before') : null) ?? errors.ends?.[0] ?? null">
                    <input :id="id" v-model="form.ends" type="time" class="field-input tabular" required />
                </AppField>
            </div>
            <AppField
                v-slot="{ id, describedby }"
                class="sm:col-span-2"
                :label="t('education_lectures.live.join_url')"
                :hint="t('education_lectures.live.join_hint', { sites: sites.map((site) => t(`education_lectures.live.sites.${site}`)).join(', ') })"
                :error="(linkBad ? t('education_lectures.fields.video_https') : null) ?? errors.join_url?.[0] ?? null"
            >
                <input :id="id" v-model="form.join_url" type="url" inputmode="url" class="field-input" dir="ltr" maxlength="500" placeholder="https://" required :aria-describedby="describedby" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.live.meeting_code')" :error="errors.meeting_code?.[0] ?? null" optional>
                <input :id="id" v-model="form.meeting_code" class="field-input" dir="ltr" maxlength="100" autocomplete="off" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_lectures.live.passcode')" :error="errors.passcode?.[0] ?? null" optional>
                <input :id="id" v-model="form.passcode" class="field-input" dir="ltr" maxlength="100" autocomplete="off" />
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('education_lectures.live.note')" :error="errors.note?.[0] ?? null" optional>
                <textarea :id="id" v-model="form.note" class="field-input min-h-20" maxlength="1000" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton v-if="(liveClass || setup.postable.value.length) && sites.length" variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ liveClass ? t('education_lectures.dialog.change') : t('education_lectures.live.schedule') }}</AppButton>
        </template>
    </AppDialog>
</template>
