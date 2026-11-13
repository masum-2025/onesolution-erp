<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { CalendarClock, CheckCheck, Printer } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { readPref, writePref } from '@/lib/storage';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import { useTimetableSetup } from '../setup';
import { clashMessages, cellKey, newOpId, orderedDays, pickRemembered, rowsFromPeriods, rangeText, statusTone } from '../lib';
import WeekGrid from '../components/WeekGrid.vue';
import SlotDialog from '../components/SlotDialog.vue';

/**
 * A section's weekly routine. Managers start a routine (bell times, or a copy
 * of another section's), add, change, move (drag) and remove classes, and
 * publish; teachers only read the sections they teach. Clashes show before a
 * class is saved. The server checks every step again.
 */
const orgId = currentOrganization().id;
const api = timetableApi(orgId);
const router = useRouter();
const setup = useTimetableSetup();

const sectionId = ref('');
const clashCells = ref({});

// The last section picked here (an id only, no personal data).
watch(() => setup.sections.value, (sections) => {
    if (!sectionId.value) sectionId.value = pickRemembered(sections, readPref(`timetable.section.${orgId}`)) || sections[0]?.id || '';
}, { immediate: true });
watch(sectionId, (id) => id && writePref(`timetable.section.${orgId}`, id));

const section = computed(() => setup.sections.value.find((item) => item.id === sectionId.value) ?? null);
const routineId = computed(() => section.value?.timetable?.id ?? null);
const routine = useResource(() => (routineId.value ? api.routine(routineId.value) : Promise.resolve(null)), { immediate: false });
watch(routineId, () => routine.reload(), { immediate: true });

const grid = computed(() => routine.data.value?.data ?? null);
const names = computed(() => routine.data.value?.meta ?? {});
const rows = computed(() => rowsFromPeriods(grid.value?.bells?.periods));
const days = computed(() => orderedDays(grid.value?.days, setup.days.value));
const manage = computed(() => setup.can('manage'));
const published = computed(() => grid.value?.status === 'published');

// Only the subjects of the section's curriculum (from setup), in curriculum order.
const subjectChoices = computed(() => section.value?.subjects ?? []);

async function afterChange() {
    await setup.reload();
    await routine.reload();
}

// Starting a routine.
const startBells = ref('');
const copyFrom = ref('');
const starting = ref(false);
watch(() => setup.bells.value, (list) => {
    if (!startBells.value || !list.some((item) => item.id === startBells.value)) startBells.value = list[0]?.id ?? '';
}, { immediate: true });
const copyable = computed(() => setup.sections.value.filter((item) => item.timetable && item.id !== sectionId.value));
watch(sectionId, () => { copyFrom.value = ''; clashCells.value = {}; });
async function start() {
    starting.value = true;
    try {
        const made = (await api.start({ section_id: sectionId.value, bell_schedule_id: startBells.value, op_id: newOpId() })).data;
        if (copyFrom.value) {
            const result = await api.copy(made.id, section.value && setup.sections.value.find((item) => item.id === copyFrom.value).timetable.id);
            const skipped = result.skipped ?? [];
            toast.success(t('timetable.start.copied', { copied: result.copied ?? 0, skipped: skipped.length }));
        } else {
            toast.success(t('timetable.start.started'));
        }
        await afterChange();
    } catch (error) {
        toast.error(error.errors?.bell_schedule_id?.[0] ?? error.message);
    } finally {
        starting.value = false;
    }
}

// Publishing.
const publishing = ref(false);
async function publish() {
    const yes = await confirmAction({ title: t('timetable.publish.title'), message: t('timetable.publish.text'), confirmLabel: t('timetable.publish.confirm') });
    if (!yes) return;
    publishing.value = true;
    try {
        await api.publish(grid.value.id, grid.value.version);
        toast.success(t('timetable.publish.done'));
        await afterChange();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
        if (error.code === 'version_conflict') await afterChange();
    } finally {
        publishing.value = false;
    }
}

// Adding and changing a class.
const dialog = ref({ open: false, slot: null, start: {} });
const openAdd = ({ day, row }) => { dialog.value = { open: true, slot: null, start: { day, period_id: row.key } }; };
const openSlot = (slot) => { dialog.value = { open: true, slot, start: {} }; };
const closeDialog = () => { dialog.value.open = false; };
async function saved() {
    closeDialog();
    await routine.reload();
}
async function conflict() {
    closeDialog();
    await afterChange();
}

// Dragging a class: try the cell while hovering, save on drop.
let probeId = 0;
async function probe(target) {
    const id = ++probeId;
    if (!target) {
        clashCells.value = {};
        return;
    }
    const { slot, day, row } = target;
    try {
        const result = await api.check(grid.value.id, {
            day, period_id: row.key, subject_id: slot.subject_id, teacher_id: slot.teacher_id, room_id: slot.room_id, group_label: slot.group_label, slot_id: slot.id,
        });
        if (id === probeId) clashCells.value = clashMessages(result.data).length ? { [cellKey(day, row.key)]: clashMessages(result.data) } : {};
    } catch {
        if (id === probeId) clashCells.value = {};
    }
}
async function drop({ slot, day, row }) {
    try {
        await api.changeSlot(grid.value.id, slot.id, { day, period_id: row.key, base_version: slot.version });
        toast.success(t('timetable.slot.moved'));
        clashCells.value = {};
        await routine.reload();
    } catch (error) {
        if (error.code === 'clash') {
            clashCells.value = { [cellKey(day, row.key)]: clashMessages(error) };
            toast.error(clashMessages(error)[0] ?? error.message);
        } else {
            toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
            if (error.code === 'version_conflict') await afterChange();
        }
    }
}

const printPage = () => window.print();
// The guide takes plain texts only, so the rule values sit in a line on the page.
const rulesNote = computed(() => t('timetable.page.rules', {
    days: (setup.rules.value.working_days ?? []).map((day) => t(`timetable.days.${day}`)).join(', '),
    max: setup.rules.value.max_periods_per_teacher_day || t('timetable.page.no_limit'),
}));
const openTeacher = (id) => router.push({ name: 'timetable-teacher', params: { id } });
const openRoom = (id) => router.push({ name: 'timetable-room', params: { id } });

const exported = computed(() => ({
    module: 'timetable',
    page: 'timetable.routine',
    columns: [
        { key: 'day', label: t('timetable.fields.day') }, { key: 'time', label: t('timetable.fields.period') }, { key: 'subject', label: t('timetable.fields.subject') },
        { key: 'teacher', label: t('timetable.fields.teacher') }, { key: 'room', label: t('timetable.fields.room') },
    ],
    rows: (grid.value?.slots ?? []).map((slot) => ({
        day: t(`timetable.days.${slot.day}`), time: rangeText(slot.starts_at, slot.ends_at),
        subject: textIn(names.value.subjects?.[slot.subject_id]?.name), teacher: names.value.teachers?.[slot.teacher_id] ?? '', room: names.value.rooms?.[slot.room_id]?.name ?? '',
    })),
}));
const sectionTitle = computed(() => (section.value ? `${textIn(section.value.level)} · ${section.value.name}` : ''));
</script>

<template>
    <PageFrame
        guide="timetable.guide.routine"
        :guide-settings="{ name: 'module-settings', params: { module: 'timetable' } }"
        :title="t('timetable.page.title')"
        :description="t('timetable.page.text')"
        width="full"
        :export="grid ? exported : null"
    >
        <template v-if="grid" #actions>
            <AppButton :icon="Printer" @click="printPage">{{ t('timetable.page.print') }}</AppButton>
            <AppButton v-if="manage && !published" variant="primary" :icon="CheckCheck" :loading="publishing" :disabled="!grid.slots.length" @click="publish">{{ t('timetable.publish.button') }}</AppButton>
        </template>

        <ErrorState v-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <SkeletonRows v-else-if="setup.loading.value && !setup.data.value" :rows="5" />
        <section v-else-if="!setup.sections.value.length" class="card">
            <EmptyState :icon="CalendarClock" :title="t('timetable.page.no_sections')" :text="t('timetable.page.no_sections_text')" />
        </section>
        <template v-else>
            <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
                <div class="w-full sm:w-72">
                    <AppField v-slot="{ id }" :label="t('timetable.fields.section')">
                        <select :id="id" v-model="sectionId" class="field-input">
                            <option v-for="item in setup.sections.value" :key="item.id" :value="item.id">{{ textIn(item.level) }} · {{ item.name }}{{ item.timetable ? '' : ` — ${t('timetable.page.no_routine')}` }}</option>
                        </select>
                    </AppField>
                </div>
                <AppBadge v-if="grid" :tone="statusTone(grid.status)" dot>{{ t(`timetable.status.${grid.status}`) }}</AppBadge>
            </div>
            <p v-if="manage" class="mb-3 text-[12.5px] text-muted print:hidden">{{ rulesNote }}</p>
            <h2 v-if="grid" class="mb-3 hidden text-lg font-semibold print:block">{{ sectionTitle }}</h2>

            <ErrorState v-if="routine.error.value" :error="routine.error.value" @retry="routine.reload()" />
            <SkeletonRows v-else-if="routine.loading.value && !grid && routineId" :rows="6" />

            <!-- No routine yet: start one or copy another section's. -->
            <section v-else-if="!routineId" class="card space-y-4 p-4">
                <template v-if="manage">
                    <div>
                        <h2 class="text-[15px] font-semibold">{{ t('timetable.start.title') }}</h2>
                        <p class="text-[13px] text-muted">{{ t('timetable.start.text') }}</p>
                    </div>
                    <EmptyState v-if="!setup.bells.value.length" :icon="CalendarClock" :title="t('timetable.start.no_bells')" :text="t('timetable.start.no_bells_text')">
                        <AppButton variant="primary" @click="router.push({ name: 'timetable-bells' })">{{ t('timetable.start.go_bells') }}</AppButton>
                    </EmptyState>
                    <form v-else class="grid gap-3 sm:grid-cols-2" @submit.prevent="start">
                        <AppField v-slot="{ id }" :label="t('timetable.fields.bells')">
                            <select :id="id" v-model="startBells" class="field-input">
                                <option v-for="item in setup.bells.value" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                            </select>
                        </AppField>
                        <AppField v-if="copyable.length" v-slot="{ id }" :label="t('timetable.start.copy')" :hint="t('timetable.start.copy_hint')" optional>
                            <select :id="id" v-model="copyFrom" class="field-input">
                                <option value="">{{ t('timetable.start.copy_none') }}</option>
                                <option v-for="item in copyable" :key="item.id" :value="item.id">{{ textIn(item.level) }} · {{ item.name }}</option>
                            </select>
                        </AppField>
                        <div class="sm:col-span-2">
                            <AppButton type="submit" variant="primary" :loading="starting" :disabled="!startBells">{{ t('timetable.start.button') }}</AppButton>
                        </div>
                    </form>
                </template>
                <EmptyState v-else :icon="CalendarClock" :title="t('timetable.page.no_routine')" :text="t('timetable.page.no_routine_text')" />
            </section>

            <template v-else-if="grid">
                <p v-if="manage && !published" class="mb-3 text-[13px] text-muted print:hidden">{{ t('timetable.page.draft_note') }}</p>
                <WeekGrid
                    :days="days"
                    :rows="rows"
                    :slots="grid.slots"
                    :names="names"
                    :today="setup.today.value"
                    :editable="manage"
                    :linkable="manage"
                    :clashes="clashCells"
                    @add="openAdd"
                    @open="openSlot"
                    @probe="probe"
                    @drop="drop"
                    @teacher="openTeacher"
                    @room="openRoom"
                />
            </template>
        </template>

        <SlotDialog
            v-if="grid && manage"
            :open="dialog.open"
            :api="api"
            :routine="grid"
            :slot="dialog.slot"
            :start="dialog.start"
            :days="days"
            :periods="grid.bells?.periods ?? []"
            :subjects="subjectChoices"
            :teachers="setup.teachers.value"
            :rooms="setup.rooms.value"
            @close="closeDialog"
            @saved="saved"
            @removed="saved"
            @conflict="conflict"
        />
    </PageFrame>
</template>
