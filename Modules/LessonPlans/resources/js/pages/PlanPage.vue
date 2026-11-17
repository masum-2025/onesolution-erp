<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BookOpenCheck, CalendarRange, CheckCircle2, Circle, ListChecks, MoreHorizontal, NotebookPen, RotateCcw, Users } from 'lucide-vue-next';
import { AppBadge, AppButton, AppField, AppMenu, EmptyState, ErrorState, PageFrame, SkeletonRows, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { lessonPlansApi } from '../api';
import { useLessonPlansSetup } from '../setup';
import { STATE_TONES, progressTone, remember, remembered, sendOrKeep, topicState } from '../lib';
import ProgressBar from '../components/ProgressBar.vue';
import DatesDialog from '../components/DatesDialog.vue';
import TopicDoneDialog from '../components/TopicDoneDialog.vue';

/**
 * A subject's lesson plan in one section, as a checklist a teacher uses on a
 * phone in class: each lesson with its topics, planned days, taught or not,
 * behind in red. One tap ticks a topic as taught today (kept on the phone
 * without a network when Offline mode is on); the menu sets days, adds a
 * note or a lecture link, or takes a tick back. The page remembers the last
 * section and subject.
 */
const route = useRoute();
const router = useRouter();
const api = lessonPlansApi(currentOrganization().id);
const setup = useLessonPlansSetup();
const last = remembered('plan');
const sectionId = ref(String(route.query.section_id ?? last.section ?? ''));
const subjectId = ref(String(route.query.subject_id ?? last.subject ?? ''));
const section = computed(() => setup.sections.value.find((item) => item.id === sectionId.value) ?? null);
const subjects = computed(() => section.value?.subjects ?? []);
const ready = computed(() => Boolean(section.value && subjects.value.some((item) => item.id === subjectId.value)));

const view = useResource(() => (ready.value ? api.plan(sectionId.value, subjectId.value) : Promise.resolve(null)));
watch([sectionId, subjectId], () => {
    if (section.value && !subjects.value.some((item) => item.id === subjectId.value)) subjectId.value = subjects.value[0]?.id ?? '';
    remember('plan', { section: sectionId.value, subject: subjectId.value });
    router.replace({ query: ready.value ? { section_id: sectionId.value, subject_id: subjectId.value } : {} });
    view.reload();
});
// A remembered choice becomes usable once the setup is in.
watch(ready, (now, before) => {
    if (now && !before && !view.data.value) view.reload();
});
// The first section and subject the person teaches (or sees), once the setup is in.
watch(() => setup.sections.value, (sections) => {
    if (!sections.length || section.value) return;
    const mine = sections.find((item) => item.subjects.some((subject) => subject.may_plan)) ?? sections[0];
    sectionId.value = mine.id;
    subjectId.value = (mine.subjects.find((subject) => subject.may_plan) ?? mine.subjects[0])?.id ?? '';
}, { immediate: true });

const plan = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? {});
const today = computed(() => meta.value.today ?? setup.today.value);
const mayPlan = computed(() => meta.value.may_plan === true);
const summary = computed(() => plan.value?.summary ?? null);
const pending = reactive(new Set());
const busy = ref(null);

const subjectName = (item) => [item.code, textIn(item.name)].filter(Boolean).join(' · ');
const range = (from, to) => (from ? (to && to !== from ? t('lesson_plans.plan.range', { from: formatDate(from), to: formatDate(to) }) : formatDate(from)) : '');

function stateOf(topic) {
    return pending.has(topic.id) ? 'waiting' : topicState(topic.plan, today.value);
}

function failed(error) {
    toast.error(error.code === 'version_conflict' ? t('lesson_plans.conflict') : error.message);
    if (error.code === 'version_conflict') view.reload();
}

/** One tap: taught today. */
async function tick(topic) {
    busy.value = topic.id;
    const body = { section_id: sectionId.value, base_version: topic.plan.version, op_id: newOpId() };
    try {
        const sent = await sendOrKeep(() => api.done(topic.id, body), { topic_id: topic.id, section_id: sectionId.value, base_version: topic.plan.version });
        if (sent.sent) {
            view.data.value = sent.result;
            toast.success(t('lesson_plans.plan.ticked', { topic: topic.title }));
        } else {
            pending.add(topic.id);
            toast.success(t('lesson_plans.offline.kept'));
        }
    } catch (error) {
        failed(error);
    } finally {
        busy.value = null;
    }
}

async function undo(topic) {
    busy.value = topic.id;
    try {
        view.data.value = await api.undo(topic.id, sectionId.value, topic.plan.version);
        toast.success(t('lesson_plans.plan.undone'));
    } catch (error) {
        failed(error);
    } finally {
        busy.value = null;
    }
}

// The two dialogs.
const dialog = reactive({ kind: null, topic: null, saving: false, errors: {} });
const links = ref(null);
function open(kind, topic) {
    Object.assign(dialog, { kind, topic, saving: false, errors: {} });
    if (kind === 'done' && links.value === null && setup.linksAvailable.value) {
        api.links(sectionId.value, subjectId.value).then((answer) => { links.value = answer.data; }).catch(() => { links.value = { available: false, lectures: [], homework: [] }; });
    }
}
watch([sectionId, subjectId], () => { links.value = null; });

async function saveDialog(body) {
    const topic = dialog.topic;
    dialog.saving = true;
    dialog.errors = {};
    try {
        view.data.value = dialog.kind === 'dates'
            ? await api.setDates(topic.id, { section_id: sectionId.value, base_version: topic.plan.version, ...body })
            : await api.done(topic.id, { section_id: sectionId.value, base_version: topic.plan.version, op_id: newOpId(), ...body });
        toast.success(dialog.kind === 'dates' ? t('lesson_plans.plan.dates_saved') : t('lesson_plans.plan.ticked', { topic: topic.title }));
        dialog.kind = null;
    } catch (error) {
        dialog.errors = error.errors ?? {};
        if (!error.errors) failed(error);
    } finally {
        dialog.saving = false;
    }
}

function menu(topic) {
    const done = Boolean(topic.plan.done_on);
    return [
        { key: 'dates', label: t('lesson_plans.plan.set_dates'), icon: CalendarRange, onSelect: () => open('dates', topic) },
        { key: 'done', label: done ? t('lesson_plans.plan.change_done') : t('lesson_plans.plan.done_details'), icon: NotebookPen, onSelect: () => open('done', topic) },
        ...(done ? [{ key: 'undo', label: t('lesson_plans.plan.undo'), icon: RotateCcw, danger: true, onSelect: () => undo(topic) }] : []),
    ];
}

const exported = computed(() => ({
    module: 'lesson_plans',
    page: 'lesson_plans.plan',
    columns: [
        { key: 'lesson', label: t('lesson_plans.fields.lesson') },
        { key: 'topic', label: t('lesson_plans.fields.topic') },
        { key: 'planned_start', label: t('lesson_plans.fields.planned_start'), type: 'date' },
        { key: 'planned_end', label: t('lesson_plans.fields.planned_end'), type: 'date' },
        { key: 'done_on', label: t('lesson_plans.fields.done_on'), type: 'date' },
        { key: 'state', label: t('lesson_plans.fields.state') },
    ],
    rows: (plan.value?.lessons ?? []).flatMap((lesson) => lesson.topics.map((topic) => ({
        lesson: lesson.title, topic: topic.title, planned_start: topic.plan.planned_start, planned_end: topic.plan.planned_end,
        done_on: topic.plan.done_on, state: t(`lesson_plans.states.${stateOf(topic)}`),
    }))),
}));
</script>

<template>
    <PageFrame
        guide="lesson_plans.guide.plan"
        :guide-settings="{ name: 'module-settings', params: { module: 'lesson_plans' } }"
        :title="t('lesson_plans.plan.title')"
        :description="t('lesson_plans.plan.text')"
        :export="plan ? exported : null"
    >
        <template #actions>
            <AppButton class="print:hidden" :icon="BookOpenCheck" :to="{ name: 'lesson-plans-syllabus' }">{{ t('lesson_plans.plan.open_syllabus') }}</AppButton>
        </template>

        <SkeletonRows v-if="setup.loading.value && !setup.data.value" :rows="5" />
        <ErrorState v-else-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <section v-else-if="!setup.sections.value.length" class="card">
            <EmptyState :icon="Users" :title="t('lesson_plans.plan.no_sections_title')" :text="t('lesson_plans.plan.no_sections_text')" />
        </section>
        <template v-else>
            <div class="mb-4 grid gap-3 print:hidden sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('lesson_plans.fields.section')">
                    <select :id="id" v-model="sectionId" class="field-input">
                        <option v-for="item in setup.sections.value" :key="item.id" :value="item.id">{{ textIn(item.level) }} · {{ item.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('lesson_plans.fields.subject')">
                    <select :id="id" v-model="subjectId" class="field-input" :disabled="!subjects.length">
                        <option v-for="item in subjects" :key="item.id" :value="item.id">{{ subjectName(item) }}{{ item.may_plan ? '' : ` (${t('lesson_plans.plan.read_only')})` }}</option>
                    </select>
                </AppField>
            </div>

            <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="6" />
            <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
            <section v-else-if="ready && view.data.value && !plan" class="card">
                <EmptyState :icon="ListChecks" :title="t('lesson_plans.plan.no_syllabus_title')" :text="t('lesson_plans.plan.no_syllabus_text')">
                    <AppButton variant="primary" :to="{ name: 'lesson-plans-syllabus' }">{{ t('lesson_plans.plan.open_syllabus') }}</AppButton>
                </EmptyState>
            </section>
            <template v-else-if="plan">
                <section class="card mb-4 p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-[13px] text-muted">{{ textIn(meta.levels?.[plan.level_id]?.name) }} · {{ meta.section?.name }} · {{ subjectName(meta.subjects?.[plan.subject_id] ?? {}) }}</p>
                            <p v-if="meta.teachers?.length" class="text-[13px] text-fg-2">{{ t('lesson_plans.plan.teachers', { names: meta.teachers.join(', ') }) }}</p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <AppBadge tone="neutral">{{ t('lesson_plans.plan.topics_n', { n: formatNumber(summary.topics) }) }}</AppBadge>
                            <AppBadge tone="ok">{{ t('lesson_plans.plan.done_n', { n: formatNumber(summary.done) }) }}</AppBadge>
                            <AppBadge v-if="summary.behind" tone="bad">{{ t('lesson_plans.plan.behind_n', { n: formatNumber(summary.behind) }) }}</AppBadge>
                        </div>
                    </div>
                    <ProgressBar class="mt-3" :done="summary.done_percent" :due="summary.due_percent" :tone="progressTone(summary)" />
                    <p v-if="!mayPlan" class="mt-2 text-[12.5px] text-muted">{{ t('lesson_plans.plan.read_only_text') }}</p>
                </section>

                <section v-if="!summary.topics" class="card">
                    <EmptyState :icon="ListChecks" :title="t('lesson_plans.plan.no_topics_title')" :text="t('lesson_plans.plan.no_topics_text')">
                        <AppButton :to="{ name: 'lesson-plans-syllabus' }">{{ t('lesson_plans.plan.open_syllabus') }}</AppButton>
                    </EmptyState>
                </section>

                <div class="space-y-3">
                    <section v-for="(lesson, index) in plan.lessons" :key="lesson.id" class="card overflow-hidden">
                        <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line bg-subtle/60 px-4 py-2.5">
                            <h2 class="text-[14.5px] font-semibold text-fg">{{ formatNumber(index + 1) }}. {{ lesson.title }}</h2>
                            <p class="text-[12.5px] text-muted tabular">
                                {{ t('lesson_plans.plan.lesson_done', { done: formatNumber(lesson.done), of: formatNumber(lesson.topics.length) }) }}
                                <template v-if="lesson.planned_start"> · {{ range(lesson.planned_start, lesson.planned_end) }}</template>
                            </p>
                        </header>
                        <p v-if="!lesson.topics.length" class="px-4 py-3 text-[13px] text-muted">{{ t('lesson_plans.plan.lesson_empty') }}</p>
                        <ul v-else class="divide-y divide-line">
                            <li v-for="topic in lesson.topics" :key="topic.id" class="flex items-start gap-3 px-4 py-3" :class="stateOf(topic) === 'behind' ? 'bg-bad-soft/40' : ''">
                                <button
                                    type="button"
                                    class="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-full ring-1 ring-inset transition disabled:opacity-50"
                                    :class="topic.plan.done_on || pending.has(topic.id) ? 'bg-ok text-white ring-ok' : 'text-muted ring-line-strong hover:bg-ok-soft hover:text-ok'"
                                    :aria-label="topic.plan.done_on ? t('lesson_plans.plan.taught_on', { day: formatDate(topic.plan.done_on) }) : t('lesson_plans.plan.tick_today', { topic: topic.title })"
                                    :disabled="!mayPlan || busy === topic.id || Boolean(topic.plan.done_on) || pending.has(topic.id)"
                                    @click="tick(topic)"
                                >
                                    <CheckCircle2 v-if="topic.plan.done_on || pending.has(topic.id)" class="size-5" aria-hidden="true" />
                                    <Circle v-else class="size-5" aria-hidden="true" />
                                </button>
                                <div class="min-w-0 flex-1">
                                    <p class="text-[14px] font-medium text-fg" :class="topic.plan.done_on ? 'text-fg-2' : ''">{{ topic.title }}</p>
                                    <p class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px] text-muted">
                                        <AppBadge :tone="stateOf(topic) === 'waiting' ? 'warn' : STATE_TONES[stateOf(topic)]">{{ t(`lesson_plans.states.${stateOf(topic)}`) }}</AppBadge>
                                        <span v-if="topic.plan.done_on" class="tabular">{{ t('lesson_plans.plan.taught_on', { day: formatDate(topic.plan.done_on) }) }}</span>
                                        <span v-if="topic.plan.planned_start" class="tabular">{{ t('lesson_plans.plan.planned', { range: range(topic.plan.planned_start, topic.plan.planned_end) }) }}</span>
                                        <span v-if="topic.periods">{{ t('lesson_plans.plan.periods_n', { n: formatNumber(topic.periods) }) }}</span>
                                    </p>
                                    <p v-if="topic.plan.lecture || topic.plan.homework" class="mt-1 text-[12.5px] text-fg-2">
                                        <span v-if="topic.plan.lecture">{{ t('lesson_plans.plan.lecture_link', { title: topic.plan.lecture.title }) }}</span>
                                        <span v-if="topic.plan.homework">{{ t('lesson_plans.plan.homework_link', { title: topic.plan.homework.title }) }}</span>
                                    </p>
                                    <p v-if="topic.plan.note" class="mt-1 text-[12.5px] text-fg-2">{{ topic.plan.note }}</p>
                                </div>
                                <AppMenu v-if="mayPlan && !pending.has(topic.id)" class="print:hidden" :items="menu(topic)" :label="t('lesson_plans.actions.more')">
                                    <template #trigger="{ toggle, attrs }">
                                        <AppButton size="icon-sm" variant="ghost" :icon="MoreHorizontal" :aria-label="t('lesson_plans.actions.more')" v-bind="attrs" @click="toggle(false)" />
                                    </template>
                                </AppMenu>
                            </li>
                        </ul>
                    </section>
                </div>
            </template>
        </template>

        <DatesDialog :open="dialog.kind === 'dates'" :topic="dialog.topic" :saving="dialog.saving" :errors="dialog.errors" @close="dialog.kind = null" @save="saveDialog" />
        <TopicDoneDialog :open="dialog.kind === 'done'" :topic="dialog.topic" :today="today" :links="links" :saving="dialog.saving" :errors="dialog.errors" @close="dialog.kind = null" @save="saveDialog" />
    </PageFrame>
</template>
