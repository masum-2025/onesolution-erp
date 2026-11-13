<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CalendarClock, Trash2, TriangleAlert } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { confirmAction } from '@/lib/dialogs';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { clashMessages, newOpId, rangeText } from '../lib';

/**
 * Adding a class to a routine, or changing, moving or removing one. The
 * teacher is left empty to mean the subject's teacher (Education names
 * them); every change is tried against the routine (nothing saved) as it is
 * made, so the clashes show before saving. The server checks again.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    routine: { type: Object, default: null },
    // The class to change; null to add one.
    slot: { type: Object, default: null },
    // Where a new class starts: { day, period_id }.
    start: { type: Object, default: () => ({}) },
    days: { type: Array, default: () => [] },
    periods: { type: Array, default: () => [] },
    subjects: { type: Array, default: () => [] },
    teachers: { type: Array, default: () => [] },
    rooms: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'saved', 'removed', 'conflict']);

const form = reactive({ day: '', period_id: '', subject_id: '', teacher_id: '', room_id: '', group_label: '' });
const errors = ref({});
const clashes = ref([]);
const busy = ref(false);
let opId = '';
let timer = null;

const classPeriods = computed(() => props.periods.filter((period) => !period.is_break));
const number = (value) => formatNumber(value);
const periodLabel = (period) => `${textIn(period.name)} · ${rangeText(period.starts_at, period.ends_at, number)}`;

watch(() => props.open, (open) => {
    if (!open) {
        clearTimeout(timer);
        return;
    }
    errors.value = {};
    clashes.value = [];
    opId = newOpId();
    const slot = props.slot;
    Object.assign(form, slot
        ? { day: slot.day, period_id: slot.period_id, subject_id: slot.subject_id, teacher_id: slot.teacher_id ?? '', room_id: slot.room_id ?? '', group_label: slot.group_label ?? '' }
        : { day: props.start.day ?? props.days[0] ?? '', period_id: props.start.period_id ?? classPeriods.value[0]?.id ?? '', subject_id: '', teacher_id: '', room_id: '', group_label: '' });
    if (slot) tryIt();
});

/**
 * The body of the call: no room means "no room"; no teacher leaves teacher_id
 * out, so the server puts the subject's teacher (a null would mean "nobody").
 */
function body() {
    return {
        day: form.day, period_id: form.period_id, subject_id: form.subject_id,
        ...(form.teacher_id ? { teacher_id: form.teacher_id } : {}),
        room_id: form.room_id || null, group_label: form.group_label.trim() || null,
    };
}

// Try the class against the routine a moment after the last change.
watch(form, () => {
    if (!props.open) return;
    clearTimeout(timer);
    timer = setTimeout(tryIt, 350);
});
async function tryIt() {
    if (!props.routine || !form.subject_id || !form.day || !form.period_id) {
        clashes.value = [];
        return;
    }
    try {
        const result = await props.api.check(props.routine.id, { ...body(), ...(props.slot ? { slot_id: props.slot.id } : {}) });
        clashes.value = clashMessages(result.data);
    } catch {
        clashes.value = [];
    }
}

async function save() {
    errors.value = {};
    busy.value = true;
    try {
        const result = props.slot
            ? await props.api.changeSlot(props.routine.id, props.slot.id, { ...body(), base_version: props.slot.version })
            : await props.api.addSlot(props.routine.id, { ...body(), op_id: opId });
        toast.success(t(props.slot ? 'timetable.slot.changed' : 'timetable.slot.added'));
        emit('saved', result);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('timetable.conflict'));
            emit('conflict');
        } else if (error.code === 'clash') {
            clashes.value = clashMessages(error);
        } else {
            errors.value = error.errors ?? {};
            if (!Object.keys(errors.value).length) toast.error(error.message);
            else if (error.message && !error.errors?.subject_id) toast.error(error.message);
        }
    } finally {
        busy.value = false;
    }
}

async function remove() {
    const yes = await confirmAction({ title: t('timetable.slot.remove_title'), message: t('timetable.slot.remove_text'), confirmLabel: t('timetable.slot.remove'), danger: true });
    if (!yes) return;
    busy.value = true;
    try {
        await props.api.removeSlot(props.routine.id, props.slot.id, props.slot.version);
        toast.success(t('timetable.slot.removed'));
        emit('removed');
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
        if (error.code === 'version_conflict') emit('conflict');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="CalendarClock" :title="slot ? t('timetable.slot.edit_title') : t('timetable.slot.new_title')" :description="t('timetable.slot.text')" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="save">
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('timetable.fields.day')" :error="errors.day?.[0]">
                    <select :id="id" v-model="form.day" class="field-input">
                        <option v-for="day in days" :key="day" :value="day">{{ t(`timetable.days.${day}`) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('timetable.fields.period')" :error="errors.period_id?.[0]">
                    <select :id="id" v-model="form.period_id" class="field-input">
                        <option v-for="period in classPeriods" :key="period.id" :value="period.id">{{ periodLabel(period) }}</option>
                    </select>
                </AppField>
            </div>
            <AppField v-slot="{ id }" :label="t('timetable.fields.subject')" :error="errors.subject_id?.[0]">
                <select :id="id" v-model="form.subject_id" class="field-input" required>
                    <option value="" disabled>{{ t('timetable.fields.subject_pick') }}</option>
                    <option v-for="subject in subjects" :key="subject.id" :value="subject.id">{{ subject.name_text || textIn(subject.name) }}{{ subject.code ? ` (${subject.code})` : '' }}</option>
                </select>
            </AppField>
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('timetable.fields.teacher')" :hint="t('timetable.fields.teacher_hint')" :error="errors.teacher_id?.[0]">
                    <select :id="id" v-model="form.teacher_id" class="field-input">
                        <option value="">{{ t('timetable.fields.teacher_default') }}</option>
                        <option v-for="teacher in teachers" :key="teacher.id" :value="teacher.id">{{ teacher.name }}{{ teacher.code ? ` (${teacher.code})` : '' }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('timetable.fields.room')" :error="errors.room_id?.[0]" optional>
                    <select :id="id" v-model="form.room_id" class="field-input">
                        <option value="">{{ t('timetable.fields.room_none') }}</option>
                        <option v-for="room in rooms" :key="room.id" :value="room.id">{{ room.name }}{{ room.code ? ` (${room.code})` : '' }}</option>
                    </select>
                </AppField>
            </div>
            <AppField v-slot="{ id }" :label="t('timetable.fields.group')" :hint="t('timetable.fields.group_hint')" :error="errors.group_label?.[0]" optional>
                <input :id="id" v-model="form.group_label" class="field-input" maxlength="40" />
            </AppField>

            <div v-if="clashes.length" class="rounded-lg border border-bad/30 bg-bad-soft p-3 text-[13px] text-bad" role="alert">
                <p class="mb-1 flex items-center gap-1.5 font-medium"><TriangleAlert class="size-4" aria-hidden="true" />{{ t('timetable.slot.clashes') }}</p>
                <ul class="list-disc ps-5"><li v-for="message in clashes" :key="message">{{ message }}</li></ul>
            </div>
            <button type="submit" class="sr-only" tabindex="-1">{{ t('core.actions.save') }}</button>
        </form>
        <template #footer>
            <AppButton v-if="slot" variant="danger-soft" :icon="Trash2" :disabled="busy" @click="remove">{{ t('timetable.slot.remove') }}</AppButton>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!form.subject_id" @click="save">{{ slot ? t('timetable.slot.save_change') : t('timetable.slot.save_new') }}</AppButton>
        </template>
    </AppDialog>
</template>
