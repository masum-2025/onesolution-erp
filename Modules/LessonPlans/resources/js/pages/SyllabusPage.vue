<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { ArrowDown, ArrowUp, BookPlus, FileText, FileUp, ListPlus, ListTree, MoreHorizontal, Pencil, Trash2 } from 'lucide-vue-next';
import { AppButton, AppField, AppMenu, EmptyState, ErrorState, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { lessonPlansApi } from '../api';
import { useLessonPlansSetup } from '../setup';
import { remember, remembered } from '../lib';
import TitlesDialog from '../components/TitlesDialog.vue';
import ItemDialog from '../components/ItemDialog.vue';

/**
 * The syllabus of a subject for a class in the session: its lessons and
 * topics in order, a file (the printed syllabus) and a note. Many lessons or
 * topics go in at once (one per line). A new syllabus can start as a copy of
 * another (last year's). Something already taught cannot be deleted. Who may
 * only read sees it without the buttons; the server checks every change.
 */
const api = lessonPlansApi(currentOrganization().id);
const setup = useLessonPlansSetup();
const last = remembered('syllabus');
const levelId = ref(last.level ?? '');
const subjectId = ref(last.subject ?? '');
const level = computed(() => setup.levels.value.find((item) => item.id === levelId.value) ?? null);
const subjects = computed(() => level.value?.subjects ?? []);
const subject = computed(() => subjects.value.find((item) => item.id === subjectId.value) ?? null);
const mayEdit = computed(() => subject.value?.may_edit === true);

watch(() => setup.levels.value, (levels) => {
    if (!levels.length || level.value) return;
    const mine = levels.find((item) => item.subjects.some((one) => one.may_edit)) ?? levels[0];
    levelId.value = mine.id;
    subjectId.value = (mine.subjects.find((one) => one.may_edit) ?? mine.subjects[0])?.id ?? '';
}, { immediate: true });

/** This session's syllabus of the class and subject, or null; and others of the subject to copy from. */
const view = useResource(async () => {
    if (!level.value || !subject.value || !setup.session.value) return null;
    const found = await api.syllabi({ session_id: setup.session.value.id, level_id: levelId.value, subject_id: subjectId.value });
    if (found.data.length) return { syllabus: await api.syllabus(found.data[0].id), others: [] };
    const others = await api.syllabi({ subject_id: subjectId.value });
    return { syllabus: null, others: others.data.filter((item) => item.topics > 0), names: others.meta };
});
watch([levelId, subjectId], () => {
    if (level.value && !subject.value) subjectId.value = subjects.value[0]?.id ?? '';
    remember('syllabus', { level: levelId.value, subject: subjectId.value });
    view.reload();
});
watch(() => setup.session.value, () => view.reload());

const syllabus = computed(() => view.data.value?.syllabus?.data ?? null);
const others = computed(() => view.data.value?.others ?? []);
const otherNames = computed(() => view.data.value?.names ?? {});
const sessionName = (id) => textIn(setup.sessions.value.find((item) => item.id === id)?.name) || '—';
const subjectName = (item) => [item?.code, textIn(item?.name)].filter(Boolean).join(' · ');
const topicCount = computed(() => (syllabus.value?.lessons ?? []).reduce((sum, lesson) => sum + lesson.topics.length, 0));
const busy = ref(false);

function took(answer, message) {
    view.data.value = { ...view.data.value, syllabus: answer };
    if (message) toast.success(message);
}

async function run(action, message) {
    busy.value = true;
    try {
        const answer = await action();
        if (answer?.data?.lessons) took(answer, message);
        else {
            if (message) toast.success(message);
            view.reload();
        }
        return true;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('lesson_plans.conflict') : error.errors?.file?.[0] ?? error.message);
        if (error.code === 'version_conflict') view.reload();
        return false;
    } finally {
        busy.value = false;
    }
}

// Start (empty or as a copy).
const copyFrom = ref('');
function start() {
    run(() => api.startSyllabus({ level_id: levelId.value, subject_id: subjectId.value, session_id: setup.session.value.id, copy_from_id: copyFrom.value || null }),
        copyFrom.value ? t('lesson_plans.syllabus.copied') : t('lesson_plans.syllabus.started'));
}

// Adding many at once.
const titles = reactive({ open: false, kind: 'lessons', lesson: null, saving: false, error: '' });
function openTitles(kind, lesson = null) {
    Object.assign(titles, { open: true, kind, lesson, saving: false, error: '' });
}
async function saveTitles(list, periods) {
    titles.saving = true;
    titles.error = '';
    try {
        await (titles.kind === 'topics' ? api.addTopics(titles.lesson.id, list, periods) : api.addLessons(syllabus.value.id, list));
        took(await api.syllabus(syllabus.value.id), t('lesson_plans.syllabus.added', { n: formatNumber(list.length) }));
        titles.open = false;
    } catch (error) {
        titles.error = Object.values(error.errors ?? {})[0]?.[0] ?? error.message;
    } finally {
        titles.saving = false;
    }
}

// Changing one.
const item = reactive({ open: false, kind: 'lesson', row: null, saving: false, errors: {} });
function openItem(kind, row) {
    Object.assign(item, { open: true, kind, row, saving: false, errors: {} });
}
async function saveItem(changes) {
    item.saving = true;
    item.errors = {};
    try {
        const body = { ...changes, base_version: item.row.version };
        took(await (item.kind === 'topic' ? api.saveTopic(item.row.id, body) : api.saveLesson(item.row.id, body)), t('lesson_plans.syllabus.saved'));
        item.open = false;
    } catch (error) {
        item.errors = error.errors ?? {};
        if (!error.errors) {
            toast.error(error.code === 'version_conflict' ? t('lesson_plans.conflict') : error.message);
            if (error.code === 'version_conflict') view.reload();
        }
    } finally {
        item.saving = false;
    }
}

/** Swap places with the neighbour (up: -1, down: +1). */
function move(kind, list, index, step) {
    const row = list[index];
    const other = list[index + step];
    if (!other) return;
    const save = kind === 'topic' ? api.saveTopic : api.saveLesson;
    const [a, b] = [row.sort_order, other.sort_order === row.sort_order ? row.sort_order + step : other.sort_order];
    run(async () => {
        await save(row.id, { sort_order: b, base_version: row.version });
        return save(other.id, { sort_order: a, base_version: other.version });
    });
}

async function remove(kind, row) {
    const yes = await confirmAction({
        title: t(`lesson_plans.syllabus.remove_${kind}_title`),
        message: t(`lesson_plans.syllabus.remove_${kind}_text`, { title: row.title }),
        confirmLabel: t('lesson_plans.actions.remove'),
        danger: true,
    });
    if (!yes) return;
    run(() => (kind === 'topic' ? api.removeTopic(row.id) : api.removeLesson(row.id)), t('lesson_plans.syllabus.removed'));
}

async function removeSyllabus() {
    const yes = await confirmAction({
        title: t('lesson_plans.syllabus.remove_all_title'),
        message: t('lesson_plans.syllabus.remove_all_text'),
        confirmLabel: t('lesson_plans.actions.remove'),
        danger: true,
    });
    if (yes) run(() => api.removeSyllabus(syllabus.value.id), t('lesson_plans.syllabus.removed'));
}

function lessonMenu(lesson, index) {
    const lessons = syllabus.value.lessons;
    return [
        { key: 'edit', label: t('lesson_plans.actions.edit'), icon: Pencil, onSelect: () => openItem('lesson', lesson) },
        { key: 'up', label: t('lesson_plans.actions.up'), icon: ArrowUp, disabled: index === 0, onSelect: () => move('lesson', lessons, index, -1) },
        { key: 'down', label: t('lesson_plans.actions.down'), icon: ArrowDown, disabled: index === lessons.length - 1, onSelect: () => move('lesson', lessons, index, 1) },
        { divider: true },
        { key: 'remove', label: t('lesson_plans.actions.remove'), icon: Trash2, danger: true, onSelect: () => remove('lesson', lesson) },
    ];
}

function topicMenu(lesson, topic, index) {
    return [
        { key: 'edit', label: t('lesson_plans.actions.edit'), icon: Pencil, onSelect: () => openItem('topic', topic) },
        { key: 'up', label: t('lesson_plans.actions.up'), icon: ArrowUp, disabled: index === 0, onSelect: () => move('topic', lesson.topics, index, -1) },
        { key: 'down', label: t('lesson_plans.actions.down'), icon: ArrowDown, disabled: index === lesson.topics.length - 1, onSelect: () => move('topic', lesson.topics, index, 1) },
        { divider: true },
        { key: 'remove', label: t('lesson_plans.actions.remove'), icon: Trash2, danger: true, onSelect: () => remove('topic', topic) },
    ];
}

// The file and the note.
const fileInput = ref(null);
function pickFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (file.size > (setup.rules.value.max_file_kb ?? 10240) * 1024) {
        toast.error(t('lesson_plans.syllabus.file_too_big', { max: formatNumber(Math.max(1, Math.floor((setup.rules.value.max_file_kb ?? 10240) / 1024))) }));
        return;
    }
    run(() => api.setFile(syllabus.value.id, file), t('lesson_plans.syllabus.file_saved'));
}
async function removeFile() {
    const yes = await confirmAction({ title: t('lesson_plans.syllabus.file_remove_title'), message: t('lesson_plans.syllabus.file_remove_text'), confirmLabel: t('lesson_plans.actions.remove'), danger: true });
    if (yes) run(() => api.removeFile(syllabus.value.id), t('lesson_plans.syllabus.file_removed'));
}
const note = ref('');
watch(syllabus, (value) => { note.value = value?.note ?? ''; }, { immediate: true });
const noteChanged = computed(() => syllabus.value && (note.value.trim() || null) !== (syllabus.value.note ?? null));
function saveNote() {
    run(() => api.saveNote(syllabus.value.id, note.value.trim() || null, syllabus.value.version), t('lesson_plans.syllabus.saved'));
}

const exported = computed(() => ({
    module: 'lesson_plans',
    page: 'lesson_plans.syllabus',
    columns: [
        { key: 'number', label: t('lesson_plans.fields.number') },
        { key: 'lesson', label: t('lesson_plans.fields.lesson') },
        { key: 'topic', label: t('lesson_plans.fields.topic') },
        { key: 'periods', label: t('lesson_plans.fields.periods'), type: 'number' },
    ],
    rows: (syllabus.value?.lessons ?? []).flatMap((lesson, index) => (lesson.topics.length ? lesson.topics : [{ title: '', periods: null }]).map((topic, place) => ({
        number: `${index + 1}.${topic.title ? place + 1 : ''}`, lesson: lesson.title, topic: topic.title, periods: topic.periods,
    }))),
}));
</script>

<template>
    <PageFrame
        guide="lesson_plans.guide.syllabus"
        :guide-settings="{ name: 'module-settings', params: { module: 'lesson_plans' } }"
        :title="t('lesson_plans.syllabus.title')"
        :description="setup.session.value ? t('lesson_plans.syllabus.text', { session: textIn(setup.session.value.name) }) : t('lesson_plans.syllabus.text_plain')"
        :export="syllabus ? exported : null"
    >
        <template v-if="syllabus && mayEdit" #actions>
            <AppButton class="print:hidden" variant="primary" :icon="ListPlus" @click="openTitles('lessons')">{{ t('lesson_plans.syllabus.add_lessons') }}</AppButton>
        </template>

        <SkeletonRows v-if="setup.loading.value && !setup.data.value" :rows="5" />
        <ErrorState v-else-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <section v-else-if="!setup.session.value || !setup.levels.value.length" class="card">
            <EmptyState :icon="ListTree" :title="t('lesson_plans.syllabus.no_classes_title')" :text="t('lesson_plans.syllabus.no_classes_text')" />
        </section>
        <template v-else>
            <div class="mb-4 grid gap-3 print:hidden sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('lesson_plans.fields.class')">
                    <select :id="id" v-model="levelId" class="field-input">
                        <option v-for="row in setup.levels.value" :key="row.id" :value="row.id">{{ textIn(row.name) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('lesson_plans.fields.subject')">
                    <select :id="id" v-model="subjectId" class="field-input">
                        <option v-for="row in subjects" :key="row.id" :value="row.id">{{ subjectName(row) }}</option>
                    </select>
                </AppField>
            </div>

            <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="6" />
            <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />

            <!-- No syllabus yet: start it, empty or from another. -->
            <section v-else-if="view.data.value && !syllabus" class="card p-5">
                <EmptyState :icon="BookPlus" :title="t('lesson_plans.syllabus.none_title')" :text="mayEdit ? t('lesson_plans.syllabus.none_text') : t('lesson_plans.syllabus.none_read_only')" />
                <div v-if="mayEdit" class="mx-auto mt-2 grid max-w-md gap-3">
                    <AppField v-if="others.length" v-slot="{ id }" :label="t('lesson_plans.syllabus.copy_from')" :hint="t('lesson_plans.syllabus.copy_hint')" optional>
                        <select :id="id" v-model="copyFrom" class="field-input">
                            <option value="">{{ t('lesson_plans.syllabus.start_empty') }}</option>
                            <option v-for="row in others" :key="row.id" :value="row.id">
                                {{ sessionName(row.session_id) }} · {{ textIn(otherNames.levels?.[row.level_id]?.name) }} · {{ t('lesson_plans.syllabus.topics_n', { n: formatNumber(row.topics) }) }}
                            </option>
                        </select>
                    </AppField>
                    <AppButton variant="primary" :icon="BookPlus" :loading="busy" @click="start">{{ copyFrom ? t('lesson_plans.syllabus.start_copy') : t('lesson_plans.syllabus.start') }}</AppButton>
                </div>
            </section>

            <template v-else-if="syllabus">
                <section class="card mb-4 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-[13px] text-fg-2">
                            {{ t('lesson_plans.syllabus.counts', { lessons: formatNumber(syllabus.lessons.length), topics: formatNumber(topicCount) }) }}
                        </p>
                        <div class="flex flex-wrap items-center gap-2 print:hidden">
                            <a v-if="syllabus.file" :href="syllabus.file.url" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 text-[13px] font-medium text-brand-text hover:underline">
                                <FileText class="size-4" aria-hidden="true" />{{ syllabus.file.name }}
                            </a>
                            <template v-if="mayEdit">
                                <input ref="fileInput" type="file" class="sr-only" :accept="setup.fileTypes.value.join(',')" @change="pickFile" />
                                <AppButton size="sm" :icon="FileUp" :loading="busy" @click="fileInput?.click()">{{ syllabus.file ? t('lesson_plans.syllabus.file_change') : t('lesson_plans.syllabus.file_add') }}</AppButton>
                                <AppButton v-if="syllabus.file" size="sm" variant="ghost" @click="removeFile">{{ t('lesson_plans.syllabus.file_remove') }}</AppButton>
                            </template>
                        </div>
                    </div>
                    <AppField v-if="mayEdit" v-slot="{ id }" class="mt-3 print:hidden" :label="t('lesson_plans.fields.note')" :hint="t('lesson_plans.syllabus.note_hint')" optional>
                        <textarea :id="id" v-model="note" class="field-input" rows="2" maxlength="2000" />
                    </AppField>
                    <p v-else-if="syllabus.note" class="mt-3 whitespace-pre-line text-[13px] text-fg-2">{{ syllabus.note }}</p>
                    <div v-if="mayEdit && noteChanged" class="mt-2 print:hidden">
                        <AppButton size="sm" variant="primary" :loading="busy" @click="saveNote">{{ t('lesson_plans.actions.save') }}</AppButton>
                    </div>
                </section>

                <section v-if="!syllabus.lessons.length" class="card">
                    <EmptyState :icon="ListPlus" :title="t('lesson_plans.syllabus.no_lessons_title')" :text="t('lesson_plans.syllabus.no_lessons_text')">
                        <AppButton v-if="mayEdit" variant="primary" :icon="ListPlus" @click="openTitles('lessons')">{{ t('lesson_plans.syllabus.add_lessons') }}</AppButton>
                    </EmptyState>
                </section>

                <div class="space-y-3">
                    <section v-for="(lesson, index) in syllabus.lessons" :key="lesson.id" class="card overflow-hidden">
                        <header class="flex items-start justify-between gap-2 border-b border-line bg-subtle/60 px-4 py-2.5">
                            <div class="min-w-0">
                                <h2 class="text-[14.5px] font-semibold text-fg">{{ formatNumber(index + 1) }}. {{ lesson.title }}</h2>
                                <p v-if="lesson.note" class="text-[12.5px] text-muted">{{ lesson.note }}</p>
                            </div>
                            <div v-if="mayEdit" class="flex shrink-0 items-center gap-1 print:hidden">
                                <AppButton size="sm" variant="ghost" :icon="ListPlus" @click="openTitles('topics', lesson)">{{ t('lesson_plans.syllabus.add_topics') }}</AppButton>
                                <AppMenu :items="lessonMenu(lesson, index)" :label="t('lesson_plans.actions.more')">
                                    <template #trigger="{ toggle, attrs }">
                                        <AppButton size="icon-sm" variant="ghost" :icon="MoreHorizontal" :aria-label="t('lesson_plans.actions.more')" v-bind="attrs" @click="toggle(false)" />
                                    </template>
                                </AppMenu>
                            </div>
                        </header>
                        <p v-if="!lesson.topics.length" class="px-4 py-3 text-[13px] text-muted">{{ t('lesson_plans.syllabus.lesson_empty') }}</p>
                        <ol v-else class="divide-y divide-line">
                            <li v-for="(topic, place) in lesson.topics" :key="topic.id" class="flex items-start gap-3 px-4 py-2.5">
                                <span class="w-10 shrink-0 pt-0.5 text-[12.5px] text-muted tabular">{{ formatNumber(index + 1) }}.{{ formatNumber(place + 1) }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-[14px] text-fg">{{ topic.title }}</p>
                                    <p v-if="topic.periods || topic.note" class="text-[12.5px] text-muted">
                                        <span v-if="topic.periods">{{ t('lesson_plans.plan.periods_n', { n: formatNumber(topic.periods) }) }}</span>
                                        <span v-if="topic.periods && topic.note"> · </span>{{ topic.note }}
                                    </p>
                                </div>
                                <AppMenu v-if="mayEdit" class="print:hidden" :items="topicMenu(lesson, topic, place)" :label="t('lesson_plans.actions.more')">
                                    <template #trigger="{ toggle, attrs }">
                                        <AppButton size="icon-sm" variant="ghost" :icon="MoreHorizontal" :aria-label="t('lesson_plans.actions.more')" v-bind="attrs" @click="toggle(false)" />
                                    </template>
                                </AppMenu>
                            </li>
                        </ol>
                    </section>
                </div>

                <div v-if="mayEdit" class="mt-6 flex justify-end print:hidden">
                    <AppButton variant="danger-soft" :icon="Trash2" @click="removeSyllabus">{{ t('lesson_plans.syllabus.remove_all') }}</AppButton>
                </div>
            </template>
        </template>

        <TitlesDialog :open="titles.open" :kind="titles.kind" :lesson-title="titles.lesson?.title ?? ''" :saving="titles.saving" :error="titles.error" @close="titles.open = false" @save="saveTitles" />
        <ItemDialog :open="item.open" :kind="item.kind" :item="item.row" :saving="item.saving" :errors="item.errors" @close="item.open = false" @save="saveItem" />
    </PageFrame>
</template>
