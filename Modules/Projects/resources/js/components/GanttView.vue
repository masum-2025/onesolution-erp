<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { chartRange, span } from '../gantt';
import GanttChart from './GanttChart.vue';
import GanttList from './GanttList.vue';
import ShiftDialog from './ShiftDialog.vue';

/**
 * The project's Gantt (PJ-8), loaded on its own (lazy) when the "Gantt"
 * view is chosen. Wide screens get the chart, phones a date-ordered list.
 * A move on the chart first asks the server what it pushes; if later
 * tasks move, the person chooses; afterwards "Undo" puts the days back.
 */
const props = defineProps({
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
    stamp: { type: String, default: '' }, // tasks' versions: reload when the board changes them
});
const emit = defineEmits(['open', 'changed']);

const state = ref('loading'); // loading | ready | error
const chart = ref(null);
const canPlan = ref(false);
const zoom = ref('day');
const busy = ref(false);
const asking = ref(null); // { task, starts_on, due_on, moves }

async function load() {
    if (!chart.value) state.value = 'loading';
    try {
        const answer = await props.calls.gantt(props.projectId);
        chart.value = answer.data;
        canPlan.value = answer.meta.can.plan;
        state.value = 'ready';
    } catch {
        state.value = chart.value ? 'ready' : 'error';
    }
}
load();
watch(() => props.stamp, load);

const wide = ref(true);
let media = null;
const measure = () => { wide.value = media.matches; };
onMounted(() => { media = window.matchMedia('(min-width: 768px)'); measure(); media.addEventListener('change', measure); });
onBeforeUnmount(() => media?.removeEventListener('change', measure));

const dated = computed(() => (chart.value?.tasks ?? []).filter((task) => span(task)));
const undated = computed(() => (chart.value?.tasks ?? []).filter((task) => !span(task)));
const range = computed(() => (chart.value ? chartRange(chart.value) : null));
const zooms = computed(() => [{ value: 'day', label: t('projects.gantt.days') }, { value: 'week', label: t('projects.gantt.weeks') }]);

async function move({ task, starts_on, due_on }) {
    if (busy.value) return;
    busy.value = true;
    try {
        const { data } = await props.calls.schedule(props.projectId, task.id, { starts_on, due_on, preview: true });
        if (data.moves.length) {
            asking.value = { task, starts_on, due_on, moves: data.moves };
        } else {
            await apply({ task, starts_on, due_on }, false);
        }
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

async function apply({ task, starts_on, due_on }, moveFollowing) {
    busy.value = true;
    const before = [task, ...(moveFollowing ? asking.value?.moves ?? [] : []).map((item) => chart.value.tasks.find((one) => one.id === item.id)).filter(Boolean)]
        .map((one) => ({ id: one.id, starts_on: one.starts_on, due_on: one.due_on }));
    try {
        const answer = await props.calls.schedule(props.projectId, task.id, { starts_on, due_on, base_version: task.version, move_following: moveFollowing });
        asking.value = null;
        const changed = [answer.data, ...answer.moved];
        toast.success(t(answer.moved.length ? 'projects.gantt.moved_many' : 'projects.gantt.moved', { count: answer.moved.length }), {
            action: { label: t('projects.team.undo'), run: () => undo(before, changed) },
        });
        await load();
        emit('changed');
    } catch (error) {
        toast.error(error.message);
        if (error.code === 'version_conflict') await load();
    } finally {
        busy.value = false;
    }
}

/** Put the days back, one task at a time, each with the version it now has. */
async function undo(before, changed) {
    try {
        for (const old of before) {
            const now = changed.find((one) => one.id === old.id);
            if (!now) continue;
            await props.calls.schedule(props.projectId, old.id, { starts_on: old.starts_on, due_on: old.due_on, base_version: now.version, move_following: false });
        }
        toast.success(t('projects.gantt.undone'));
    } catch (error) {
        toast.error(error.message);
    }
    await load();
    emit('changed');
}
</script>

<template>
    <section :aria-label="t('projects.gantt.title')">
        <p v-if="state === 'loading'" class="card px-5 py-6 text-center text-[13px] text-muted">{{ t('projects.gantt.loading') }}</p>
        <p v-else-if="state === 'error'" class="card px-5 py-6 text-center text-[13px] text-bad">
            {{ t('projects.gantt.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <p v-if="!chart.tasks.length" class="card px-5 py-6 text-center text-[13.5px] text-muted">{{ t('projects.gantt.empty') }}</p>
            <template v-else>
                <div v-if="dated.length && wide" class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-[12px] text-muted">
                    <AppSegmented v-model="zoom" size="sm" :label="t('projects.gantt.zoom')" :options="zooms" />
                    <span>{{ t(canPlan ? 'projects.gantt.hint_plan' : 'projects.gantt.hint_read') }}</span>
                    <span class="ms-auto flex flex-wrap items-center gap-3" aria-hidden="true">
                        <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-5 rounded" style="background: var(--color-brand)" />{{ t('projects.task_statuses.doing') }}</span>
                        <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-5 rounded" style="background: repeating-linear-gradient(45deg, var(--color-warn) 0 3px, transparent 3px 6px)" />{{ t('projects.task_statuses.blocked') }}</span>
                        <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-5 rounded border-2" style="border-color: var(--color-bad)" />{{ t('projects.gantt.late') }}</span>
                        <span class="flex items-center gap-1"><span class="inline-block w-5 border-t-2 border-dashed" style="border-color: var(--color-bad)" />{{ t('projects.gantt.clash_short') }}</span>
                    </span>
                </div>
                <p v-if="!dated.length" class="card px-5 py-6 text-center text-[13.5px] text-muted">{{ t('projects.gantt.no_days') }}</p>
                <GanttChart v-else-if="wide" :tasks="dated" :links="chart.links" :milestones="chart.milestones" :today="chart.today" :week-starts="chart.week_starts"
                    :range="range" :zoom="zoom" :can-plan="canPlan && !busy" @open="(id) => emit('open', id)" @move="move" />
                <GanttList v-else :tasks="dated" :links="chart.links" @open="(id) => emit('open', id)" />

                <div v-if="undated.length" class="mt-3 rounded-xl border border-dashed border-line px-4 py-3">
                    <p class="mb-2 text-[12.5px] text-muted">{{ t('projects.gantt.undated', { count: undated.length }) }}</p>
                    <ul class="flex flex-wrap gap-2">
                        <li v-for="task in undated" :key="task.id">
                            <button type="button" class="rounded-full border border-line px-3 py-1 text-[12.5px] hover:bg-subtle" @click="emit('open', task.id)">{{ task.title }}</button>
                        </li>
                    </ul>
                </div>
            </template>
        </template>

        <ShiftDialog :open="!!asking" :task="asking?.task" :moves="asking?.moves ?? []" :busy="busy"
            @close="asking = null" @only="apply(asking, false)" @all="apply(asking, true)" />
    </section>
</template>
