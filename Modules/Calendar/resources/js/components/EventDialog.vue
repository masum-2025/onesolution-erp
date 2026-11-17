<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CalendarPlus, ImagePlus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, AppSwitch, DateInput, TranslatedFields, confirmAction, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { latinDigits } from '@/lib/numbers';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { calendarApi } from '../api';
import { useCalendarSetup } from '../setup';

/**
 * Writes or changes an event: title and description in each language, days,
 * all day or times, place, kind, who it is for (and which classes), shown on
 * the website or not, and (once saved) a picture. Emits saved(event) and
 * removed(id).
 */
const props = defineProps({
    open: Boolean,
    event: { type: Object, default: null }, // an agenda item of source "event"
    day: { type: String, default: '' }, // the day picked, for a new event
});
const emit = defineEmits(['close', 'saved', 'removed']);
const api = calendarApi(currentOrganization().id);
const setup = useCalendarSetup();
const blank = () => ({
    title: {}, description: {}, place: '', starts_on: props.day || setup.today.value, ends_on: '', all_day: true, starts_at: '', ends_at: '',
    kind: 'event', audience: 'everyone', level_ids: [], show_on_website: false,
});
const form = reactive(blank());
const errors = ref({});
const saving = ref(false);
const current = ref(null);
const opId = ref('');

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    current.value = props.event;
    opId.value = newOpId();
    const event = props.event;
    Object.assign(form, event ? {
        title: { ...event.title }, description: { ...(event.description ?? {}) }, place: event.place ?? '', starts_on: event.starts_on,
        ends_on: event.ends_on !== event.starts_on ? event.ends_on : '', all_day: !event.starts_at, starts_at: event.starts_at ?? '', ends_at: event.ends_at ?? '',
        kind: event.kind, audience: event.audience, level_ids: [...(event.level_ids ?? [])], show_on_website: event.show_on_website,
    } : blank());
});

const audiences = computed(() => setup.audiences.value.map((value) => ({ value, label: t(`calendar.audiences.${value}`) })));
const err = (field) => errors.value?.[field]?.[0];
const time = (value) => latinDigits(String(value ?? '')).trim();

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        title: form.title, description: form.description, place: form.place.trim() || null,
        starts_on: latinDigits(form.starts_on), ends_on: form.ends_on ? latinDigits(form.ends_on) : null,
        starts_at: form.all_day ? null : time(form.starts_at) || null, ends_at: form.all_day ? null : time(form.ends_at) || null,
        kind: form.kind, audience: form.audience, level_ids: form.audience === 'staff' ? [] : form.level_ids, show_on_website: form.show_on_website,
        ...(current.value ? { base_version: current.value.version } : { op_id: opId.value }),
    };
    try {
        const answer = await api.saveEvent(body, current.value?.id ?? null);
        current.value = answer.data;
        toast.success(t('calendar.event.saved'));
        emit('saved', answer.data);
        if (!props.event) emit('close');
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!error.errors) toast.error(error.code === 'version_conflict' ? t('calendar.conflict') : error.message);
    } finally {
        saving.value = false;
    }
}

async function remove() {
    const yes = await confirmAction({ title: t('calendar.event.remove_title'), message: t('calendar.event.remove_text', { title: textIn(current.value.title) }), confirmLabel: t('calendar.actions.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removeEvent(current.value.id);
        toast.success(t('calendar.event.removed'));
        emit('removed', current.value.id);
        emit('close');
    } catch (error) {
        toast.error(error.message);
    }
}

// The picture (an event that is saved).
const fileInput = ref(null);
const picturing = ref(false);
async function pickPicture(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const maxKb = setup.rules.value.max_picture_kb ?? 2048;
    if (file.size > maxKb * 1024) {
        toast.error(t('calendar.event.picture_too_big', { max: formatNumber(Math.max(1, Math.floor(maxKb / 1024))) }));
        return;
    }
    picturing.value = true;
    try {
        current.value = (await api.setPicture(current.value.id, file)).data;
        emit('saved', current.value);
    } catch (error) {
        toast.error(error.message);
    } finally {
        picturing.value = false;
    }
}
async function removePicture() {
    picturing.value = true;
    try {
        current.value = (await api.removePicture(current.value.id)).data;
        emit('saved', current.value);
    } catch (error) {
        toast.error(error.message);
    } finally {
        picturing.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="CalendarPlus" :title="event ? t('calendar.event.edit_title') : t('calendar.event.new_title')" :description="t('calendar.event.dialog_text')" @close="emit('close')">
        <form id="calendar-event" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.title" :label="t('calendar.fields.title')" required :maxlength="150" :errors="errors" error-prefix="title" autofocus />
            </div>
            <AppField v-slot="{ id }" :label="t('calendar.fields.starts_on')" :error="err('starts_on')">
                <DateInput :id="id" v-model="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('calendar.fields.ends_on')" :hint="t('calendar.event.one_day_hint')" :error="err('ends_on')" optional>
                <DateInput :id="id" v-model="form.ends_on" :min="form.starts_on" />
            </AppField>
            <div class="sm:col-span-2">
                <AppSwitch v-model="form.all_day" show-label :label="t('calendar.fields.all_day')" />
            </div>
            <template v-if="!form.all_day">
                <AppField v-slot="{ id }" :label="t('calendar.fields.starts_at')" :error="err('starts_at')">
                    <input :id="id" v-model="form.starts_at" type="time" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('calendar.fields.ends_at')" :error="err('ends_at')" optional>
                    <input :id="id" v-model="form.ends_at" type="time" class="field-input tabular" />
                </AppField>
            </template>
            <AppField v-slot="{ id }" :label="t('calendar.fields.place')" :error="err('place')" optional>
                <input :id="id" v-model="form.place" class="field-input" maxlength="150" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('calendar.fields.kind')" :error="err('kind')">
                <select :id="id" v-model="form.kind" class="field-input">
                    <option v-for="kind in setup.kinds.value" :key="kind" :value="kind">{{ t(`calendar.kinds.${kind}`) }}</option>
                </select>
            </AppField>
            <AppField class="sm:col-span-2" :label="t('calendar.fields.audience')" :hint="t(`calendar.event.audience_hint_${form.audience}`)" :error="err('audience')">
                <AppSegmented v-model="form.audience" :label="t('calendar.fields.audience')" :options="audiences" />
            </AppField>
            <fieldset v-if="form.audience !== 'staff' && setup.levels.value.length" class="sm:col-span-2 rounded-xl border border-line p-3">
                <legend class="px-1 text-[13px] font-medium text-fg">{{ t('calendar.fields.classes') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('calendar.event.classes_hint') }}</p>
                <div class="flex flex-wrap gap-x-4 gap-y-2">
                    <label v-for="level in setup.levels.value" :key="level.id" class="inline-flex items-center gap-2 text-[13px]">
                        <input v-model="form.level_ids" type="checkbox" :value="level.id" class="size-4" />{{ textIn(level.name) }}
                    </label>
                </div>
                <p v-if="err('level_ids')" class="mt-1 text-[12.5px] text-bad">{{ err('level_ids') }}</p>
            </fieldset>
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.description" :label="t('calendar.fields.description')" multiline :maxlength="2000" :errors="errors" error-prefix="description" />
            </div>
            <div class="sm:col-span-2">
                <AppSwitch v-model="form.show_on_website" :disabled="form.audience === 'staff'" show-label :label="t('calendar.fields.show_on_website')" />
                <p class="mt-1 text-[12.5px] text-muted">{{ t('calendar.event.website_hint') }}</p>
            </div>
            <div v-if="current" class="sm:col-span-2 flex flex-wrap items-center gap-3">
                <img v-if="current.picture_url" :src="current.picture_url" alt="" class="h-16 w-24 rounded-md border border-line object-cover" />
                <input ref="fileInput" type="file" class="sr-only" :accept="setup.pictureTypes.value.join(',')" @change="pickPicture" />
                <AppButton size="sm" :icon="ImagePlus" :loading="picturing" @click="fileInput?.click()">{{ current.picture_url ? t('calendar.event.picture_change') : t('calendar.event.picture_add') }}</AppButton>
                <AppButton v-if="current.picture_url" size="sm" variant="ghost" :disabled="picturing" @click="removePicture">{{ t('calendar.event.picture_remove') }}</AppButton>
            </div>
        </form>
        <template #footer>
            <AppButton v-if="current" variant="danger-soft" :icon="Trash2" class="me-auto" @click="remove">{{ t('calendar.actions.remove') }}</AppButton>
            <AppButton @click="emit('close')">{{ event ? t('calendar.actions.close') : t('calendar.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="calendar-event" variant="primary" :loading="saving">{{ t('calendar.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
