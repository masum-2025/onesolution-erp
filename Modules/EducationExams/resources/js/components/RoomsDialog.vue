<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { DoorOpen, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { examsApi } from '../api';
import { day, subjectName } from '../labels';

/**
 * Rooms and invigilators of one paper: rows of (section or the whole class,
 * a room, the teachers who watch). The server refuses a room or a teacher in
 * two papers at one time, and a paper someone else changed meanwhile.
 */
const props = defineProps({
    open: Boolean,
    examId: { type: String, required: true },
    paper: { type: Object, default: null },
    subject: { type: Object, default: null },
    sections: { type: Array, default: () => [] }, // sections of the paper's class
    fromTimetable: Boolean,
    rooms: { type: Array, default: () => [] },
    teachers: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = examsApi(currentOrganization().id);

const CUSTOM = '__custom';
const rows = ref([]);
const search = reactive({});
const saving = ref(false);
const failure = ref(null);
let seed = 0;

const blank = () => ({ key: ++seed, section_id: null, room: '', room_name: '', invigilator_ids: [] });

watch(() => props.open, (open) => {
    if (!open) return;
    failure.value = null;
    rows.value = (props.paper?.rooms ?? []).map((row) => ({
        key: ++seed,
        section_id: row.section_id ?? null,
        room: props.fromTimetable ? (row.room_id ?? (row.room_name ? CUSTOM : '')) : '',
        room_name: row.room_id && props.fromTimetable ? '' : (row.room_name ?? ''),
        invigilator_ids: [...(row.invigilator_ids ?? [])],
    }));
    if (!rows.value.length) rows.value.push(blank());
});

const needsTime = computed(() => !props.paper?.starts_at || !props.paper?.minutes);
const typed = (row) => !props.fromTimetable || row.room === CUSTOM;
const ready = computed(() => !needsTime.value && rows.value.length > 0);

function shownTeachers(row) {
    const needle = (search[row.key] ?? '').trim().toLowerCase();
    return props.teachers.filter((teacher) => !needle || `${teacher.name} ${teacher.code ?? ''}`.toLowerCase().includes(needle));
}
function toggle(row, id) {
    const at = row.invigilator_ids.indexOf(id);
    if (at >= 0) row.invigilator_ids.splice(at, 1);
    else row.invigilator_ids.push(id);
}
async function remove(index) {
    const confirmed = await confirmAction({ title: t('education_exams.rooms.remove_title'), message: t('education_exams.rooms.remove_text'), confirmLabel: t('education_exams.rooms.remove_confirm'), danger: true });
    if (confirmed) rows.value.splice(index, 1);
}

async function save() {
    saving.value = true;
    failure.value = null;
    try {
        await api.saveRooms(props.examId, props.paper.id, {
            rooms: rows.value.map((row) => ({
                section_id: row.section_id || null,
                room_id: props.fromTimetable && row.room && row.room !== CUSTOM ? row.room : null,
                room_name: typed(row) ? (row.room_name.trim() || null) : null,
                invigilator_ids: row.invigilator_ids,
            })),
            base_version: props.paper.version,
        });
        toast.success(t('education_exams.rooms.saved'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            emit('conflict');
            return;
        }
        failure.value = error.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('education_exams.rooms.title')" :description="paper ? `${subjectName(subject)}${paper.sits_on ? ' · ' + day(paper.sits_on) : ''}` : ''" :icon="DoorOpen" size="lg" @close="emit('close')">
        <form id="rooms-form" class="space-y-4" novalidate @submit.prevent="ready && save()">
            <p class="flex items-start gap-2 rounded-lg bg-subtle/60 px-4 py-3 text-[12.5px] text-muted">
                <ShieldCheck class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ t('education_exams.rooms.clash_hint') }}
            </p>
            <p v-if="needsTime" class="rounded-lg bg-warn-soft px-4 py-3 text-[13px] text-warn" role="status">{{ t('education_exams.rooms.no_time') }}</p>
            <p v-if="failure" class="rounded-lg bg-bad-soft px-4 py-3 text-[13px] text-bad" role="alert">{{ failure }}</p>

            <fieldset v-for="(row, index) in rows" :key="row.key" class="space-y-3 rounded-lg border border-line p-3">
                <legend class="px-1 text-[12.5px] font-medium text-muted">{{ t('education_exams.rooms.row', { number: formatNumber(index + 1) }) }}</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('education_exams.rooms.section')">
                        <select :id="id" v-model="row.section_id" class="field-input">
                            <option :value="null">{{ t('education_exams.routine.whole_class') }}</option>
                            <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }}</option>
                        </select>
                    </AppField>
                    <div class="space-y-2">
                        <AppField v-if="fromTimetable" v-slot="{ id }" :label="t('education_exams.rooms.room')">
                            <select :id="id" v-model="row.room" class="field-input">
                                <option value="">{{ t('education_exams.rooms.room_pick') }}</option>
                                <option v-for="room in rooms" :key="room.id" :value="room.id">{{ room.name }}{{ room.capacity ? ` (${formatNumber(room.capacity)})` : '' }}</option>
                                <option :value="CUSTOM">{{ t('education_exams.rooms.room_type') }}</option>
                            </select>
                        </AppField>
                        <AppField v-if="typed(row)" v-slot="{ id }" :label="fromTimetable ? t('education_exams.rooms.room_name') : t('education_exams.rooms.room')">
                            <input :id="id" v-model="row.room_name" maxlength="40" class="field-input" />
                        </AppField>
                    </div>
                </div>
                <div>
                    <div class="mb-1 flex items-center justify-between gap-2">
                        <span class="text-[13px] font-medium text-fg">{{ t('education_exams.rooms.teachers') }}</span>
                        <span class="text-[12px] text-muted">{{ t('education_exams.rooms.teachers_chosen', { count: formatNumber(row.invigilator_ids.length) }) }}</span>
                    </div>
                    <input v-model="search[row.key]" type="search" class="field-input mb-2" :placeholder="t('education_exams.rooms.search')" :aria-label="t('education_exams.rooms.search')" />
                    <ul class="max-h-40 divide-y divide-line overflow-y-auto rounded-lg border border-line">
                        <li v-for="teacher in shownTeachers(row)" :key="teacher.id">
                            <label class="flex min-h-10 cursor-pointer items-center gap-3 px-3 py-1.5 text-[13.5px] hover:bg-subtle/60">
                                <input type="checkbox" class="size-4" :checked="row.invigilator_ids.includes(teacher.id)" @change="toggle(row, teacher.id)" />
                                <span class="min-w-0 flex-1 truncate">{{ teacher.name }}</span>
                                <span v-if="teacher.code" class="text-[12px] text-muted">{{ teacher.code }}</span>
                            </label>
                        </li>
                        <li v-if="!shownTeachers(row).length" class="px-3 py-3 text-[13px] text-muted">{{ t('education_exams.rooms.none_found') }}</li>
                    </ul>
                </div>
                <div class="flex justify-end">
                    <AppButton size="sm" variant="ghost" :icon="Trash2" @click="remove(index)">{{ t('education_exams.rooms.remove') }}</AppButton>
                </div>
            </fieldset>

            <AppButton size="sm" :icon="Plus" @click="rows.push(blank())">{{ t('education_exams.rooms.add_row') }}</AppButton>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="rooms-form" :loading="saving" :disabled="!ready">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
