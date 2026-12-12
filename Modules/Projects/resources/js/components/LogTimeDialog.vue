<script setup>
import { computed, ref, watch } from 'vue';
import { Clock } from 'lucide-vue-next';
import { DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import { newOpId } from '@/lib/billing';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { hoursText, minutesFromText, shiftDay } from '../lib';

/**
 * Writes or changes one's own time (PJ-6): the day, how long ("1:30",
 * "1.5" or "90m"), the project and task (or the project as a whole), a
 * note and whether it is billable. The server checks again the days that
 * may still change, the day's limit and the team. A new entry carries an
 * op_id, so a second press or a resend after a lost answer makes it once.
 */
const props = defineProps({
    open: Boolean,
    calls: { type: Object, required: true },
    // [{ id, code, name, tasks: [{ id, title }] }]: where the person may write time.
    places: { type: Array, required: true },
    // An entry to change; else a new one.
    entry: { type: Object, default: null },
    day: { type: String, default: '' },
    projectId: { type: String, default: '' },
    taskId: { type: String, default: '' },
    today: { type: String, required: true },
    editDays: { type: Number, default: 7 },
});
const emit = defineEmits(['close', 'saved']);

const form = ref(null);
const errors = ref({});
const busy = ref(false);
let opId = null;

watch(() => props.open, (open) => {
    if (!open) return;
    const entry = props.entry;
    form.value = entry
        ? { project: entry.project_id, task: entry.task?.id ?? '', day: entry.worked_on, time: hoursText(entry.minutes), note: entry.note ?? '', billable: entry.billable }
        : { project: props.projectId || props.places[0]?.id || '', task: props.taskId || '', day: props.day || props.today, time: '', note: '', billable: true };
    errors.value = {};
    opId = newOpId();
}, { immediate: true });

const place = computed(() => props.places.find((item) => item.id === form.value?.project) ?? null);
const tasks = computed(() => {
    const list = place.value?.tasks ?? [];
    // A task the entry already has stays in the list even if it is no longer the person's.
    if (props.entry?.task && !list.some((task) => task.id === props.entry.task.id)) return [...list, props.entry.task];
    return list;
});
watch(() => form.value?.project, (now, before) => {
    if (before !== undefined && now !== before && form.value) form.value.task = '';
});
const minutes = computed(() => minutesFromText(form.value?.time ?? ''));
const oldest = computed(() => shiftDay(props.today, -props.editDays));

async function save() {
    if (busy.value || !form.value) return;
    if (!minutes.value) {
        errors.value = { minutes: [t('projects.time.minutes_hint')] };
        return;
    }
    busy.value = true;
    const body = { worked_on: form.value.day, minutes: minutes.value, task_id: form.value.task || null, note: form.value.note.trim() || null, billable: form.value.billable };
    try {
        const result = props.entry
            ? await props.calls.changeTime(props.entry.project_id, props.entry.id, { ...body, base_version: props.entry.version })
            : await props.calls.logTime(form.value.project, { ...body, op_id: opId });
        toast.success(t(props.entry ? 'projects.time.saved' : 'projects.time.added', { time: hoursText(result.data.minutes) }));
        emit('saved', result.data);
        emit('close');
    } catch (failure) {
        errors.value = failure.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(failure.message);
    } finally {
        busy.value = false;
    }
}

const fieldError = (name) => errors.value[name]?.[0] ?? null;
</script>

<template>
    <AppDialog :open="open" :icon="Clock" :title="t(entry ? 'projects.time.edit_title' : 'projects.time.log_title')" @close="emit('close')">
        <form v-if="form" id="log-time" class="grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-if="!entry && places.length > 1" v-slot="{ id }" :label="t('projects.time.project')" class="sm:col-span-2">
                <select :id="id" v-model="form.project" class="field-input">
                    <option v-for="item in places" :key="item.id" :value="item.id">{{ item.code }} · {{ item.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.time.task')" :error="fieldError('task_id')" class="sm:col-span-2">
                <select :id="id" v-model="form.task" class="field-input">
                    <option value="">{{ t('projects.time.whole_project') }}</option>
                    <option v-for="task in tasks" :key="task.id" :value="task.id">{{ task.title }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.time.day')" :error="fieldError('worked_on')" :hint="t('projects.time.day_hint', { days: editDays })">
                <DateInput :id="id" v-model="form.day" :min="oldest" :max="today" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.time.how_long')" :error="fieldError('minutes')" :hint="minutes ? t('projects.time.reads_as', { time: hoursText(minutes) }) : t('projects.time.minutes_hint')">
                <input :id="id" v-model="form.time" class="field-input tabular" inputmode="decimal" maxlength="8" placeholder="1:30" autocomplete="off" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.time.note')" :error="fieldError('note')" optional class="sm:col-span-2">
                <input :id="id" v-model="form.note" class="field-input" maxlength="500" :placeholder="t('projects.time.note_hint')" />
            </AppField>
            <div class="sm:col-span-2">
                <AppSwitch v-model="form.billable" :label="t('projects.time.billable')" show-label />
            </div>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('projects.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="log-time" :loading="busy" :disabled="!form?.project || !form?.day || !form?.time">{{ t(entry ? 'projects.common.save' : 'projects.time.log') }}</AppButton>
        </template>
    </AppDialog>
</template>
