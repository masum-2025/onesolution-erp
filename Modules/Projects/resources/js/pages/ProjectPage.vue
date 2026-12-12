<script setup>
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, ChartGantt, CirclePause, CirclePlay, CircleCheck, SquareKanban, LayoutTemplate, ListPlus, PenLine, Plus, RotateCcw, Send, XCircle } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { projectsApi } from '../api';
import { TASK_STATUSES, columns, orderAfterDrop, progress, projectTone } from '../lib';
import BudgetSection from '../components/BudgetSection.vue';
import FileSection from '../components/FileSection.vue';
import MilestoneSection from '../components/MilestoneSection.vue';
import MoneySection from '../components/MoneySection.vue';
import ProjectDialog from '../components/ProjectDialog.vue';
import ResultDialog from '../components/ResultDialog.vue';
import SaveTemplateDialog from '../components/SaveTemplateDialog.vue';
import TaskCard from '../components/TaskCard.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TaskDrawer from '../components/TaskDrawer.vue';
import TeamSection from '../components/TeamSection.vue';
import TimeSection from '../components/TimeSection.vue';
import TemplateTasksDialog from '../components/TemplateTasksDialog.vue';
// PJ-8: the Gantt loads only when it is chosen.
const GanttView = defineAsyncComponent(() => import('../components/GanttView.vue'));

/**
 * One project: its client, manager, days and status with the next steps,
 * its team and milestones, and its tasks on a board (one column per
 * status; grouped on phones), which can show one milestone's tasks.
 * A task opens in a drawer; ?task= in the address opens it directly.
 * The tasks can also be seen as a Gantt chart (PJ-8, ?view=gantt).
 */
const org = currentOrganization();
const calls = projectsApi(org.id);
const route = useRoute();
const router = useRouter();

const options = useResource(() => calls.options());
const data = useResource(() => calls.project(route.params.id));
const opts = computed(() => options.data.value?.data ?? null);
const project = computed(() => data.data.value?.data ?? null);
// Milestones (PJ-3): the board may show one milestone's tasks ('' all, 'none' those in none).
const milestones = ref([]);
const milestoneFilter = ref('');
const milestoneNames = computed(() => Object.fromEntries(milestones.value.map((item) => [item.id, item.title])));
watch(milestones, (list) => {
    if (milestoneFilter.value && milestoneFilter.value !== 'none' && !list.some((item) => item.id === milestoneFilter.value)) milestoneFilter.value = '';
});
const shownTasks = computed(() => {
    const list = project.value?.task_list ?? [];
    if (!milestoneFilter.value) return list;
    return list.filter((task) => (milestoneFilter.value === 'none' ? !task.milestone_id : task.milestone_id === milestoneFilter.value));
});
const board = computed(() => columns(shownTasks.value));
const moneyKey = ref(0);
// PJ-7: the budget reloads when time is approved (its labour cost changes).
const budgetKey = ref(0);
// Tasks go only to the team's managers and members (PJ-2): the pickers offer just them.
const team = ref([]);
const taskOptions = computed(() => (opts.value ? {
    ...opts.value,
    people: team.value.filter((member) => member.role !== 'viewer').map((member) => ({ id: member.user_id, name: member.name })),
    milestones: milestones.value.map((item) => ({ id: item.id, title: item.title })),
    // A new task from the board while it shows one milestone goes into it.
    milestone_id: milestoneFilter.value && milestoneFilter.value !== 'none' ? milestoneFilter.value : null,
} : null));

// Board or Gantt (PJ-8), kept in the address (?view=gantt).
const view = ref(route.query.view === 'gantt' ? 'gantt' : 'board');
const views = computed(() => [
    { value: 'board', label: t('projects.gantt.board'), icon: SquareKanban },
    { value: 'gantt', label: t('projects.gantt.title'), icon: ChartGantt },
]);
// A link added or removed in the task panel: the Gantt reloads.
const linkKey = ref(0);
const ganttStamp = computed(() => `${linkKey.value}|${(project.value?.task_list ?? []).map((task) => `${task.id}.${task.version}`).join()}`);

const openTaskId = ref(route.query.task ?? null);
const openTask = computed(() => project.value?.task_list.find((task) => task.id === openTaskId.value) ?? null);
const address = () => ({ ...(openTaskId.value ? { task: openTaskId.value } : {}), ...(view.value === 'gantt' ? { view: 'gantt' } : {}) });
watch([openTaskId, view], () => router.replace({ query: address() }));

const editing = ref(false);
// PJ-4: steps from a template into this project; the project kept as a template.
const fromTemplate = ref(false);
const savingTemplate = ref(false);
const sendingResult = ref(false);
const taskDialog = ref({ open: false, task: null });
const busy = ref(false);

const STEP_ICONS = { start: CirclePlay, hold: CirclePause, resume: CirclePlay, finish: CircleCheck, cancel: XCircle, reopen: RotateCcw };
async function step(name) {
    const answer = await confirmAction({
        title: t(`projects.steps.${name}_title`, { code: project.value.code }),
        message: t(`projects.steps.${name}_text`),
        confirmLabel: t(`projects.steps.${name}`),
        danger: name === 'cancel',
        reason: ['hold', 'cancel', 'reopen'].includes(name) ? 'required' : 'none',
    });
    if (!answer) return;
    busy.value = true;
    try {
        await calls.step(project.value.id, name, project.value.version, answer.reason);
        toast.success(t(`projects.steps.${name}_done`));
        data.reload();
    } catch (error) {
        toast.error(error.message);
        if (error.code === 'version_conflict' || error.code === 'wrong_step') data.reload();
    } finally {
        busy.value = false;
    }
}

// Drag and drop on the board (wide screens; the drawer's status buttons work everywhere).
const dragging = ref(null);
const dropOn = ref(null);
function dragStart(event, task) {
    dragging.value = task.id;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', task.id);
}
async function drop(status, beforeId) {
    const task = project.value?.task_list.find((item) => item.id === dragging.value);
    dragging.value = null;
    dropOn.value = null;
    if (!task || beforeId === task.id) return;
    const moved = task.status !== status;
    if (moved && !task.can.move) return;
    busy.value = true;
    try {
        if (moved) await calls.moveTask(project.value.id, task.id, status, task.version);
        // The order is a manager's: others only change the status.
        if (project.value.can.tasks) await calls.order(project.value.id, orderAfterDrop(project.value.task_list, task.id, status, beforeId));
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
        data.reload();
    }
}

// A task changed in the drawer: put it back on the board (or reload when it moved under us).
function taskChanged(task) {
    if (!task) return data.reload();
    const list = project.value.task_list;
    const index = list.findIndex((item) => item.id === task.id);
    if (index >= 0) list.splice(index, 1, task);
    data.reload();
}
// Its checklist changed: only the card's "done/total".
function taskCounted(checklist) {
    if (openTask.value) openTask.value.checklist = checklist;
}
function taskSaved(task) {
    taskDialog.value = { open: false, task: null };
    data.reload();
    openTaskId.value = task.id;
}
</script>

<template>
    <PageFrame guide="projects.guide.project" :guide-settings="{ name: 'module-settings', params: { module: 'projects' } }" :title="project ? project.name : ''" :resource="data" :skeleton-rows="6" width="full">
        <template #eyebrow>
            <p class="mb-1 flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                <RouterLink :to="{ name: 'projects' }" class="inline-flex items-center gap-1 hover:text-fg"><ArrowLeft class="size-3.5 rtl:rotate-180" aria-hidden="true" />{{ t('projects.list.title') }}</RouterLink>
                <span class="font-mono" dir="ltr">{{ project.code }}</span>
                <AppBadge :tone="projectTone(project.status)">{{ t(`projects.statuses.${project.status}`) }}</AppBadge>
                <AppBadge v-if="project.connected" tone="outline">{{ t('projects.result.connected') }}</AppBadge>
            </p>
        </template>
        <template #actions>
            <AppButton v-if="project.can.edit" variant="ghost" :icon="PenLine" @click="editing = true">{{ t('projects.common.edit') }}</AppButton>
            <AppButton v-if="opts?.can.templates" variant="ghost" :icon="LayoutTemplate" @click="savingTemplate = true">{{ t('projects.save_template.button') }}</AppButton>
            <AppButton v-if="project.can.send_result" :icon="Send" @click="sendingResult = true">{{ t('projects.result.button') }}</AppButton>
            <AppButton v-for="name in project.can.steps" :key="name" :variant="name === 'cancel' ? 'ghost' : 'secondary'" :class="name === 'cancel' ? 'text-bad' : ''"
                :icon="STEP_ICONS[name]" :disabled="busy" @click="step(name)">{{ t(`projects.steps.${name}`) }}</AppButton>
        </template>
        <template v-if="project">

            <section class="card mb-5 grid grid-cols-2 gap-x-6 gap-y-3 px-5 py-4 text-[13.5px] lg:grid-cols-5">
                <div><p class="text-[12px] text-muted">{{ t('projects.fields.client') }}</p><p class="font-medium">{{ project.client.name }}</p></div>
                <div><p class="text-[12px] text-muted">{{ t('projects.fields.manager') }}</p><p class="font-medium">{{ project.manager?.name ?? '—' }}</p></div>
                <div><p class="text-[12px] text-muted">{{ t('projects.fields.service') }}</p><p class="font-medium">{{ project.service ?? '—' }}</p></div>
                <div>
                    <p class="text-[12px] text-muted">{{ t('projects.fields.days') }}</p>
                    <p class="font-medium">{{ formatDate(project.starts_on) }} → <span :class="project.late ? 'text-bad' : ''">{{ project.due_on ? formatDate(project.due_on) : '—' }}</span></p>
                </div>
                <div class="col-span-2 lg:col-span-1">
                    <p class="text-[12px] text-muted">{{ t('projects.fields.progress') }}</p>
                    <p class="flex items-center gap-2">
                        <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-subtle"><span class="block h-full rounded-full bg-brand" :style="{ width: `${progress(project.tasks)}%` }" /></span>
                        <span class="tabular text-[12.5px]">{{ formatNumber(project.tasks.done) }}/{{ formatNumber(project.tasks.total) }}</span>
                    </p>
                </div>
                <p v-if="project.status_reason" class="col-span-2 rounded-lg bg-subtle px-3 py-2 text-[13px] lg:col-span-5">{{ t(`projects.reason.${project.status}`, { reason: project.status_reason }) }}</p>
                <p v-if="project.description" class="col-span-2 whitespace-pre-line text-fg-2 lg:col-span-5">{{ project.description }}</p>
            </section>

            <TeamSection :key="project.id" :project-id="project.id" :calls="calls" :stamp="project.task_list.map((task) => `${task.id}.${task.version}`).join()" @team="(list) => (team = list)" />

            <MilestoneSection :key="`m-${project.id}`" :project-id="project.id" :calls="calls" :today="opts?.today ?? ''"
                :stamp="project.task_list.map((task) => `${task.id}.${task.version}.${task.status}`).join()" @milestones="(list) => (milestones = list)" @billed="moneyKey++" />

            <FileSection :key="`f-${project.id}`" :project-id="project.id" :calls="calls" />

            <TimeSection :key="`t-${project.id}`" :project="project" :calls="calls" :today="opts?.today ?? ''" @billed="moneyKey++" @rate="data.reload()" @changed="budgetKey++" />

            <BudgetSection v-if="project.can.budget" :key="`b-${project.id}-${budgetKey}`" :project="project" :calls="calls" />

            <MoneySection :key="`money-${moneyKey}`" :project="project" :today="opts?.today ?? ''" :calls="calls" @client-changed="data.reload()" />

            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-[14.5px] font-semibold">{{ t('projects.board.title') }}</h2>
                <AppSegmented v-model="view" size="sm" :label="t('projects.gantt.view')" :options="views" />
                <label v-if="milestones.length && view === 'board'" class="ms-auto flex items-center gap-2 text-[12.5px] text-muted">
                    {{ t('projects.milestones.show') }}
                    <select v-model="milestoneFilter" class="field-input w-auto py-1 text-[12.5px]">
                        <option value="">{{ t('projects.milestones.all') }}</option>
                        <option v-for="item in milestones" :key="item.id" :value="item.id">{{ item.title }}</option>
                        <option value="none">{{ t('projects.milestones.none') }}</option>
                    </select>
                </label>
                <AppButton v-if="project.can.tasks && opts?.templates?.length" variant="secondary" :icon="ListPlus" @click="fromTemplate = true">{{ t('projects.from_template.button') }}</AppButton>
                <AppButton v-if="project.can.tasks" variant="primary" :icon="Plus" @click="taskDialog = { open: true, task: null }">{{ t('projects.task.add') }}</AppButton>
            </div>
            <p v-if="project.my_role === 'viewer' && !project.can.tasks" class="mb-3 rounded-xl border border-line bg-subtle px-4 py-2.5 text-[13px] text-fg-2">{{ t('projects.team.you_view') }}</p>
            <GanttView v-if="view === 'gantt'" :project-id="project.id" :calls="calls" :stamp="ganttStamp" @open="(id) => (openTaskId = id)" @changed="data.reload()" />
            <p v-else-if="!project.task_list.length" class="card px-5 py-6 text-center text-[13.5px] text-muted">{{ t(project.can.tasks ? 'projects.board.empty' : 'projects.board.empty_read') }}</p>
            <!-- Wide screens: a column per status. Phones: the same, one under another. -->
            <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                <section v-for="status in TASK_STATUSES" :key="status" class="rounded-2xl bg-subtle/70 p-3 transition" :aria-label="t(`projects.task_statuses.${status}`)"
                    :class="dropOn === status ? 'ring-2 ring-brand' : ''"
                    @dragover.prevent="dropOn = status" @dragleave="dropOn = dropOn === status ? null : dropOn" @drop.prevent="drop(status, null)">
                    <h3 class="mb-2 flex items-center justify-between px-1 text-[13px] font-semibold text-fg-2">
                        {{ t(`projects.task_statuses.${status}`) }}<span class="tabular text-[12px] font-normal text-muted">{{ formatNumber(board[status].length) }}</span>
                    </h3>
                    <p v-if="!board[status].length" class="px-1 py-2 text-[12.5px] text-faint">{{ t('projects.board.column_empty') }}</p>
                    <div v-else class="space-y-2">
                        <!-- Dragged to another column: its new status (its people or a manager); within one: the order (a manager). -->
                        <div v-for="task in board[status]" :key="task.id" :draggable="task.can.move || task.can.edit" :class="dragging === task.id ? 'opacity-40' : ''"
                            @dragstart="dragStart($event, task)" @dragend="dragging = null; dropOn = null" @dragover.prevent @drop.prevent.stop="drop(status, task.id)">
                            <TaskCard :task="task" :milestone="milestoneFilter ? null : milestoneNames[task.milestone_id]" @open="openTaskId = task.id" />
                        </div>
                    </div>
                </section>
            </div>
        </template>

        <TemplateTasksDialog v-if="project" :open="fromTemplate" :project-id="project.id" :templates="opts?.templates ?? []" :milestones="milestones"
            :milestone-id="taskOptions?.milestone_id ?? null" :started="project.status !== 'planned'" :calls="calls"
            @close="fromTemplate = false" @added="fromTemplate = false; data.reload()" />
        <SaveTemplateDialog :open="savingTemplate" :project="project" :calls="calls" @close="savingTemplate = false" @saved="savingTemplate = false; options.reload()" />
        <ResultDialog :open="sendingResult" :project="project" :calls="calls" @close="sendingResult = false" @sent="sendingResult = false" />
        <ProjectDialog :open="editing" :project="project" :options="opts" :calls="calls" @close="editing = false" @saved="editing = false; data.reload()" />
        <TaskDialog v-if="project" :open="taskDialog.open" :project-id="project.id" :task="taskDialog.task" :options="taskOptions" :calls="calls" @close="taskDialog = { open: false, task: null }" @saved="taskSaved" />
        <TaskDrawer v-if="project" :open="!!openTask && !taskDialog.open" :task="openTask" :project-id="project.id" :options="taskOptions" :calls="calls"
            @close="openTaskId = null" @changed="taskChanged" @counted="taskCounted" @linked="linkKey++" @edit="(task) => (taskDialog = { open: true, task })" />
    </PageFrame>
</template>
