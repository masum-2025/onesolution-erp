<script setup>
import { computed, ref, watch } from 'vue';
import { Plus } from 'lucide-vue-next';
import { textIn } from '@/lib/texts';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { canDropOn, cellKey, openingDay, periodKey, rangeText, slotsIn, timeKey } from '../lib';

/**
 * One week as a grid: columns are the days, rows the periods (a break is a
 * band across the week). On a phone it shows one day at a time under day
 * tabs, opening on today. Shared by a section's routine (editable), a
 * teacher's or a room's week and the portal (read only).
 *
 *   rows: [{ key, label, starts_at, ends_at, is_break }]
 *   by:   'period' (a class sits in its period) or 'time' (by its start and end, for weeks across sections)
 *   names: the response's meta { subjects, teachers, rooms, sections }
 */
const props = defineProps({
    days: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },
    slots: { type: Array, default: () => [] },
    names: { type: Object, default: () => ({}) },
    by: { type: String, default: 'period' },
    today: { type: String, default: '' },
    editable: Boolean,
    showSection: Boolean,
    showTeacher: { type: Boolean, default: true },
    // Teacher and room names open their own week (managers and teachers on the routine page).
    linkable: Boolean,
    // cellKey(day, rowKey) -> [clash messages] while a class is dragged or being tried.
    clashes: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['add', 'open', 'drop', 'probe', 'teacher', 'room']);

const keyOf = computed(() => (props.by === 'time' ? timeKey : periodKey));
const active = ref(openingDay(props.days, props.today));
watch(() => [props.days, props.today], () => {
    if (!props.days.includes(active.value)) active.value = openingDay(props.days, props.today);
});

const number = (value) => formatNumber(value);
const subjectName = (id) => textIn(props.names.subjects?.[id]?.name) || props.names.subjects?.[id]?.code || '';
const teacherName = (id) => props.names.teachers?.[id] ?? '';
const roomName = (id) => props.names.rooms?.[id]?.name ?? '';
const sectionName = (id) => {
    const section = props.names.sections?.[id];
    return section ? [textIn(section.level), section.name].filter(Boolean).join(' · ') : '';
};
const cells = (day, row) => slotsIn(props.slots, day, row, keyOf.value);
const dayClass = (day) => (day === active.value ? '' : 'max-md:hidden');
const columns = computed(() => `repeat(${Math.max(props.days.length, 1)}, minmax(9.5rem, 1fr))`);
const label = (row) => (row.label ? textIn(row.label) : '');

// Dragging a class to another cell (a mouse or a pen; on a phone a tap opens the class instead).
const dragging = ref(null);
const over = ref('');
function dragStart(event, slot) {
    if (!props.editable) return;
    dragging.value = slot;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', slot.id);
}
function dragOver(event, day, row) {
    if (!dragging.value || !canDropOn(dragging.value, day, row)) return;
    event.preventDefault();
    const key = cellKey(day, row.key);
    if (over.value !== key) {
        over.value = key;
        emit('probe', { slot: dragging.value, day, row });
    }
}
function dropOn(event, day, row) {
    if (!dragging.value || !canDropOn(dragging.value, day, row)) return;
    event.preventDefault();
    const slot = dragging.value;
    dragEnd();
    emit('drop', { slot, day, row });
}
function dragEnd() {
    dragging.value = null;
    over.value = '';
    emit('probe', null);
}
const bad = (day, row) => (props.clashes[cellKey(day, row.key)] ?? []).length > 0;
</script>

<template>
    <div class="week">
        <!-- Phone: one day at a time. -->
        <div v-if="days.length > 1" class="-mx-1 mb-3 flex gap-2 overflow-x-auto px-1 pb-1 md:hidden print:hidden" role="group" :aria-label="t('timetable.grid.day')">
            <button
                v-for="day in days"
                :key="day"
                type="button"
                class="shrink-0 rounded-full border px-3 py-1.5 text-[13px] transition"
                :class="active === day ? 'border-brand bg-brand text-brand-fg' : 'border-line bg-surface text-fg-2 hover:border-brand/40'"
                :aria-pressed="active === day"
                @click="active = day"
            >
                {{ t(`timetable.days.${day}`) }}<span v-if="day === today" class="ms-1 text-[11px] opacity-80">· {{ t('timetable.grid.today') }}</span>
            </button>
        </div>

        <div class="overflow-x-auto print:overflow-visible">
            <div class="grid gap-px rounded-xl border border-line bg-line md:min-w-max print:min-w-0" :style="{ '--cols': columns }" :class="'md:[grid-template-columns:7rem_var(--cols)] [grid-template-columns:1fr]'">
                <!-- Heads -->
                <div class="hidden bg-subtle p-2 text-[12px] font-medium text-muted md:block">{{ t('timetable.grid.time') }}</div>
                <div
                    v-for="day in days"
                    :key="`head-${day}`"
                    class="hidden bg-subtle p-2 text-center text-[13px] font-semibold md:block"
                    :class="day === today ? 'text-brand-text' : 'text-fg'"
                >
                    {{ t(`timetable.days.${day}`) }}
                </div>

                <template v-for="row in rows" :key="row.key">
                    <!-- A break is a band across the week. -->
                    <div v-if="row.is_break" class="bg-subtle/70 px-3 py-1.5 text-center text-[12.5px] text-muted [grid-column:1/-1]">
                        {{ label(row) || t('timetable.grid.break') }} · <span class="tabular">{{ rangeText(row.starts_at, row.ends_at, number) }}</span>
                    </div>
                    <template v-else>
                        <div class="bg-surface p-2 text-[12.5px] max-md:flex max-md:items-baseline max-md:gap-2 max-md:bg-subtle max-md:py-1.5">
                            <p v-if="label(row)" class="font-medium text-fg">{{ label(row) }}</p>
                            <p class="tabular text-muted">{{ rangeText(row.starts_at, row.ends_at, number) }}</p>
                        </div>
                        <div
                            v-for="day in days"
                            :key="`${row.key}-${day}`"
                            class="min-h-16 bg-surface p-1.5"
                            :class="[dayClass(day), bad(day, row) ? '!bg-bad-soft ring-2 ring-inset ring-bad' : over === cellKey(day, row.key) ? 'bg-brand-soft' : '']"
                            @dragover="dragOver($event, day, row)"
                            @drop="dropOn($event, day, row)"
                        >
                            <div
                                v-for="slot in cells(day, row)"
                                :key="slot.id"
                                class="mb-1 rounded-lg border border-line bg-brand-soft/60 p-1.5 text-[12.5px] leading-snug last:mb-0"
                                :class="editable ? 'cursor-pointer hover:border-brand/50' : ''"
                                :draggable="editable"
                                :tabindex="editable ? 0 : undefined"
                                :role="editable ? 'button' : undefined"
                                @click="editable && emit('open', slot)"
                                @keydown.enter="editable && emit('open', slot)"
                                @dragstart="dragStart($event, slot)"
                                @dragend="dragEnd"
                            >
                                <p class="font-semibold text-fg">{{ subjectName(slot.subject_id) }}<span v-if="slot.group_label" class="ms-1 rounded bg-subtle px-1 text-[11px] font-normal text-muted">{{ slot.group_label }}</span></p>
                                <p v-if="showSection && slot.section_id" class="text-muted">{{ sectionName(slot.section_id) }}</p>
                                <p v-if="showTeacher && slot.teacher_id" class="text-muted">
                                    <button v-if="linkable" type="button" class="underline-offset-2 hover:underline print:no-underline" @click.stop="emit('teacher', slot.teacher_id)">{{ teacherName(slot.teacher_id) }}</button>
                                    <template v-else>{{ teacherName(slot.teacher_id) }}</template>
                                </p>
                                <p v-if="slot.room_id" class="text-muted">
                                    <button v-if="linkable" type="button" class="underline-offset-2 hover:underline print:no-underline" @click.stop="emit('room', slot.room_id)">{{ roomName(slot.room_id) }}</button>
                                    <template v-else>{{ roomName(slot.room_id) }}</template>
                                </p>
                            </div>
                            <button
                                v-if="editable && !cells(day, row).length"
                                type="button"
                                class="flex h-full min-h-12 w-full items-center justify-center rounded-lg border border-dashed border-line text-faint hover:border-brand/50 hover:text-brand print:hidden"
                                :aria-label="t('timetable.grid.add_class', { day: t(`timetable.days.${day}`), period: label(row) || rangeText(row.starts_at, row.ends_at, number) })"
                                @click="emit('add', { day, row })"
                            >
                                <Plus class="size-4" aria-hidden="true" />
                            </button>
                            <!-- Split groups (Practical A / B) share a period: another group can join while every class there has a group name. -->
                            <button
                                v-else-if="editable && cells(day, row).every((slot) => slot.group_label)"
                                type="button"
                                class="mt-1 flex w-full items-center justify-center gap-1 rounded-md border border-dashed border-line py-0.5 text-[11.5px] text-faint hover:border-brand/50 hover:text-brand print:hidden"
                                @click="emit('add', { day, row })"
                            >
                                <Plus class="size-3" aria-hidden="true" />{{ t('timetable.grid.add_group') }}
                            </button>
                            <ul v-if="bad(day, row)" class="mt-1 space-y-0.5 text-[11.5px] text-bad" role="alert">
                                <li v-for="message in clashes[cellKey(day, row.key)]" :key="message">{{ message }}</li>
                            </ul>
                        </div>
                    </template>
                </template>
            </div>
        </div>
    </div>
</template>
