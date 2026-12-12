<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { addDays, daysBetween, draggedDays, span, weekday } from '../gantt';

/**
 * The Gantt chart itself (PJ-8): our own small SVG, no library. One row per
 * task with days, its bar from start to due day, arrows for "starts after"
 * links (red and dashed when the later task starts too early), milestones
 * as diamonds, a line for today. Right-to-left languages draw it mirrored.
 *
 * Who runs the project drags a bar to move it, or its end to change its
 * last day; the page asks before anything moves. A click (or Enter) opens
 * the task. Colours always come with a second sign (stripes, a tick, an
 * outline) so they are not the only signal.
 */
const props = defineProps({
    tasks: { type: Array, required: true }, // tasks with days only
    links: { type: Array, required: true },
    milestones: { type: Array, required: true },
    today: { type: String, required: true },
    weekStarts: { type: Number, default: 1 },
    range: { type: Object, required: true }, // { from, to }
    zoom: { type: String, default: 'day' }, // day | week
    canPlan: Boolean,
});
const emit = defineEmits(['open', 'move']);

const ROW = 36;
const HEAD = 44;
const BAR = 20;
const uid = Math.random().toString(36).slice(2, 8);
const rtl = ref(false);
onMounted(() => { rtl.value = getComputedStyle(root.value).direction === 'rtl'; });
const root = ref(null);

const dayWidth = computed(() => (props.zoom === 'week' ? 12 : 34));
const dayCount = computed(() => daysBetween(props.range.from, props.range.to) + 1);
const width = computed(() => dayCount.value * dayWidth.value);
const milestoneRow = computed(() => (props.milestones.some((item) => item.due_on) ? 1 : 0));
const top = computed(() => HEAD + milestoneRow.value * ROW);
const height = computed(() => top.value + props.tasks.length * ROW + 8);

/** Left edge and width of days from begin to end (mirrored right to left). */
function box(begin, end) {
    const w = (daysBetween(begin, end) + 1) * dayWidth.value;
    const offset = daysBetween(props.range.from, begin) * dayWidth.value;
    return { x: rtl.value ? width.value - offset - w : offset, w };
}
const middle = (day) => { const b = box(day, day); return b.x + b.w / 2; };

// Header: each day (day view) or each week start (week view); month names where a month begins.
const ticks = computed(() => {
    const list = [];
    for (let i = 0; i < dayCount.value; i++) {
        const day = addDays(props.range.from, i);
        const weekStart = weekday(day) === props.weekStarts;
        const monthStart = day.endsWith('-01') || i === 0;
        if (props.zoom === 'day' || weekStart || monthStart) {
            list.push({ day, x: box(day, day).x, weekStart, monthStart, label: props.zoom === 'day' || weekStart ? formatDate(day, { day: 'numeric' }) : '' });
        }
    }
    return list;
});
const showToday = computed(() => props.today >= props.range.from && props.today <= props.range.to);

// Dragging: the bar follows the pointer in whole days; nothing is sent until it is let go.
const focused = ref(null);
const drag = ref(null); // { task, mode, startX, delta, moved }
function grab(event, task, mode) {
    if (!props.canPlan || !task.can.edit || event.button > 0) return;
    event.preventDefault();
    event.currentTarget.setPointerCapture?.(event.pointerId);
    drag.value = { task, mode, startX: event.clientX, delta: 0, moved: false };
}
function follow(event) {
    if (!drag.value) return;
    const dx = event.clientX - drag.value.startX;
    if (Math.abs(dx) > 4) drag.value.moved = true;
    drag.value.delta = Math.round(dx / dayWidth.value) * (rtl.value ? -1 : 1);
}
function letGo(task) {
    const state = drag.value;
    drag.value = null;
    if (!state) return emit('open', task.id);
    if (!state.moved) return emit('open', task.id);
    if (!state.delta) return;
    const days = draggedDays(state.task, state.mode, state.delta);
    if (days) emit('move', { task: state.task, ...days });
}
function cancelDrag(event) {
    if (event.key === 'Escape') drag.value = null;
}
onMounted(() => window.addEventListener('keydown', cancelDrag));
onBeforeUnmount(() => window.removeEventListener('keydown', cancelDrag));

const rows = computed(() => props.tasks.map((task, index) => {
    const shown = drag.value?.task.id === task.id && drag.value.delta ? { ...task, ...(draggedDays(task, drag.value.mode, drag.value.delta) ?? {}) } : task;
    const bar = span(shown);
    return { task, y: top.value + index * ROW, ...box(bar.begin, bar.end), dragging: shown !== task };
}));
const rowOf = computed(() => Object.fromEntries(rows.value.map((row) => [row.task.id, row])));

const arrows = computed(() => props.links.map((link) => {
    const from = rowOf.value[link.from_task_id];
    const to = rowOf.value[link.to_task_id];
    if (!from || !to) return null;
    const sx = rtl.value ? from.x : from.x + from.w;
    const tx = rtl.value ? to.x + to.w : to.x;
    const step = rtl.value ? -8 : 8;
    const sy = from.y + ROW / 2;
    const ty = to.y + ROW / 2;
    return { id: link.id, clash: link.clash, d: `M${sx},${sy} h${step} V${ty} H${tx - step / 2}` };
}).filter(Boolean));

const FILL = { todo: 'var(--color-muted)', doing: 'var(--color-brand)', blocked: 'var(--color-warn)', done: 'var(--color-ok)' };
const label = (task) => {
    const bar = span(task);
    return `${task.title}: ${formatDate(bar.begin)} – ${formatDate(bar.end)}, ${t(`projects.task_statuses.${task.status}`)}${task.overdue ? `, ${t('projects.gantt.late')}` : ''}`;
};
</script>

<template>
    <div ref="root" class="flex overflow-hidden rounded-xl border border-line" @pointermove="follow">
        <!-- Task names beside the rows (stay put while the days scroll). -->
        <ol class="w-40 shrink-0 border-e border-line bg-subtle/50 sm:w-56" :style="{ paddingTop: `${HEAD}px` }">
            <li v-if="milestoneRow" class="flex items-center border-t border-line/60 px-2 text-[12px] font-medium text-muted" :style="{ height: `${ROW}px` }">{{ t('projects.milestones.title') }}</li>
            <li v-for="task in tasks" :key="task.id" class="flex items-center border-t border-line/60 px-2" :style="{ height: `${ROW}px` }">
                <button type="button" class="truncate text-start text-[12.5px] hover:underline" :class="task.status === 'done' ? 'text-muted line-through' : ''" @click="emit('open', task.id)">{{ task.title }}</button>
            </li>
        </ol>
        <div class="min-w-0 flex-1 overflow-x-auto">
            <svg :width="width" :height="height" class="block select-none" role="img" :aria-label="t('projects.gantt.chart_label')">
                <defs>
                    <pattern :id="`stripes-${uid}`" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                        <rect width="3" height="6" fill="var(--color-fg)" opacity="0.25" />
                    </pattern>
                    <marker :id="`arrow-${uid}`" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
                        <path d="M0,0 L8,4 L0,8 z" fill="var(--color-fg-2)" />
                    </marker>
                    <marker :id="`arrow-bad-${uid}`" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
                        <path d="M0,0 L8,4 L0,8 z" fill="var(--color-bad)" />
                    </marker>
                </defs>

                <!-- Days: week starts get a line; month names where a month begins. -->
                <g class="text-[10.5px]" aria-hidden="true">
                    <template v-for="tick in ticks" :key="tick.day">
                        <line v-if="tick.weekStart || zoom === 'day'" :x1="rtl ? tick.x + dayWidth : tick.x" :x2="rtl ? tick.x + dayWidth : tick.x" :y1="HEAD - 16" :y2="height"
                            stroke="var(--color-line)" :stroke-opacity="tick.weekStart ? 1 : 0.4" />
                        <text v-if="tick.monthStart" :x="tick.x + (rtl ? dayWidth - 3 : 3)" y="14" :text-anchor="rtl ? 'end' : 'start'" fill="var(--color-fg-2)" font-weight="600">{{ formatDate(tick.day, { month: 'short', year: 'numeric' }) }}</text>
                        <text v-if="tick.label" :x="tick.x + dayWidth / 2" :y="HEAD - 4" text-anchor="middle" fill="var(--color-muted)">{{ tick.label }}</text>
                    </template>
                </g>

                <!-- Today. -->
                <g v-if="showToday" aria-hidden="true">
                    <line :x1="middle(today)" :x2="middle(today)" :y1="HEAD - 16" :y2="height" stroke="var(--color-bad)" stroke-width="1.5" stroke-dasharray="3 3" />
                </g>

                <!-- Milestones: a diamond on their day. -->
                <g v-if="milestoneRow">
                    <g v-for="item in milestones.filter((one) => one.due_on && one.due_on >= range.from && one.due_on <= range.to)" :key="item.id" :transform="`translate(${middle(item.due_on)},${HEAD + ROW / 2})`">
                        <title>{{ item.title }} · {{ formatDate(item.due_on) }}</title>
                        <rect x="-6" y="-6" width="12" height="12" transform="rotate(45)" :fill="item.status === 'done' || item.status === 'billed' ? 'var(--color-ok)' : 'var(--color-brand)'" stroke="var(--color-fg)" stroke-width="1" />
                    </g>
                </g>

                <!-- Links: from the end of one bar to the start of the next. -->
                <g fill="none">
                    <path v-for="arrow in arrows" :key="arrow.id" :d="arrow.d" :stroke="arrow.clash ? 'var(--color-bad)' : 'var(--color-fg-2)'" stroke-width="1.4"
                        :stroke-dasharray="arrow.clash ? '4 3' : null" :marker-end="`url(#${arrow.clash ? 'arrow-bad' : 'arrow'}-${uid})`" />
                </g>

                <!-- Bars. -->
                <g v-for="row in rows" :key="row.task.id" role="button" tabindex="0" :aria-label="label(row.task)" class="outline-none"
                    @focus="focused = row.task.id" @blur="focused = null" @keydown.enter.prevent="emit('open', row.task.id)" @keydown.space.prevent="emit('open', row.task.id)">
                    <title>{{ label(row.task) }}</title>
                    <rect :x="row.x + 1" :y="row.y + (ROW - BAR) / 2" :width="Math.max(row.w - 2, 4)" :height="BAR" rx="5"
                        :fill="FILL[row.task.status] ?? FILL.todo" :fill-opacity="row.task.status === 'todo' ? 0.45 : row.task.status === 'done' ? 0.55 : 0.9"
                        :stroke="focused === row.task.id ? 'var(--color-brand)' : row.task.overdue ? 'var(--color-bad)' : 'transparent'" stroke-width="2"
                        :class="canPlan && row.task.can.edit ? (row.dragging ? 'cursor-grabbing' : 'cursor-grab') : 'cursor-pointer'"
                        :opacity="row.dragging ? 0.75 : 1"
                        @pointerdown="grab($event, row.task, 'move')" @pointerup="letGo(row.task)" />
                    <rect v-if="row.task.status === 'blocked'" :x="row.x + 1" :y="row.y + (ROW - BAR) / 2" :width="Math.max(row.w - 2, 4)" :height="BAR" rx="5" :fill="`url(#stripes-${uid})`" pointer-events="none" />
                    <text v-if="row.task.status === 'done'" :x="rtl ? row.x + row.w - 8 : row.x + 8" :y="row.y + ROW / 2 + 4" :text-anchor="rtl ? 'end' : 'start'" font-size="12" fill="var(--color-fg)" pointer-events="none" aria-hidden="true">✓</text>
                    <!-- Its end: drag to change the last day. -->
                    <rect v-if="canPlan && row.task.can.edit" :x="rtl ? row.x : row.x + row.w - 7" :y="row.y + (ROW - BAR) / 2" width="7" :height="BAR" rx="3" fill="var(--color-fg)" fill-opacity="0.18"
                        class="cursor-ew-resize" @pointerdown.stop="grab($event, row.task, 'end')" @pointerup.stop="letGo(row.task)" />
                </g>
            </svg>
        </div>
    </div>
</template>
