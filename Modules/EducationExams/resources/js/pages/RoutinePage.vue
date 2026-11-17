<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, CalendarDays, DoorOpen, Printer } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { readPref, writePref } from '@/lib/storage';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { examsApi } from '../api';
import { useExamsSetup } from '../setup';
import { subjectName } from '../labels';
import RoomsDialog from '../components/RoomsDialog.vue';

/**
 * The exam routine: every paper with its date, time, rooms and invigilators,
 * seen by class, by room or by invigilator, and printable. People who manage
 * exams set the rooms and invigilators of a paper here (the date and time are
 * set in the paper itself).
 */
const route = useRoute();
const api = examsApi(currentOrganization().id);
const setup = useExamsSetup();
const record = useResource(() => api.routine(route.params.id));
const data = computed(() => record.data.value?.data ?? null);
const papers = computed(() => data.value?.papers ?? []);

const VIEWS = ['class', 'room', 'teacher'];
const stored = readPref('exams.routine_view');
const view = ref(VIEWS.includes(stored) ? stored : 'class');
function pick(key) {
    view.value = key;
    writePref('exams.routine_view', key);
}

const subject = (paper) => data.value?.subjects?.[paper.subject_id] ?? null;
const sectionName = (id) => (id ? data.value?.sections?.find((section) => section.id === id)?.name ?? '' : t('education_exams.routine.whole_class'));
const teacherName = (id) => data.value?.invigilators?.[id] ?? '';
const whenKey = (paper) => `${paper.sits_on ?? ''} ${paper.starts_at ?? ''}`;
const byWhen = (a, b) => whenKey(a.paper).localeCompare(whenKey(b.paper));
const levelOrder = (id) => (setup.data.value?.levels ?? []).findIndex((level) => level.id === id);

/** A routine line: where (section, room) and who watches. */
function line(row) {
    return {
        section: sectionName(row.section_id),
        room: row.room_name || '',
        who: row.invigilator_ids.map(teacherName).filter(Boolean).join(', '),
    };
}

/** Entries by view: { group, title, order, paper, lines }. */
const entries = computed(() => {
    const list = [];
    for (const paper of papers.value) {
        const base = { paper, level: setup.levelName(paper.level_id) };
        if (view.value === 'class') {
            list.push({ ...base, group: paper.level_id, title: base.level, order: levelOrder(paper.level_id), lines: paper.rooms.map(line) });
        } else if (view.value === 'room') {
            if (!paper.rooms.length) list.push({ ...base, group: '', title: t('education_exams.routine.no_room_group'), order: 1, lines: [] });
            for (const row of paper.rooms) {
                const title = row.room_name || t('education_exams.routine.no_room_group');
                list.push({ ...base, group: row.room_name || '', title, order: row.room_name ? 0 : 1, lines: [line(row)] });
            }
        } else {
            let any = false;
            for (const row of paper.rooms) {
                for (const id of row.invigilator_ids) {
                    any = true;
                    list.push({ ...base, group: id, title: teacherName(id), order: 0, lines: [line(row)] });
                }
            }
            if (!any) list.push({ ...base, group: '', title: t('education_exams.routine.no_teacher_group'), order: 1, lines: paper.rooms.map(line) });
        }
    }
    return list;
});

function grouped(list) {
    const groups = new Map();
    for (const entry of [...list].sort(byWhen)) {
        if (!groups.has(entry.group)) groups.set(entry.group, { key: entry.group, title: entry.title, order: entry.order, rows: [] });
        groups.get(entry.group).rows.push(entry);
    }
    return [...groups.values()].sort((a, b) => a.order - b.order || a.title.localeCompare(b.title));
}
const dated = computed(() => grouped(entries.value.filter((entry) => entry.paper.sits_on)));
const undated = computed(() => grouped(entries.value.filter((entry) => !entry.paper.sits_on)).flatMap((group) => group.rows.map((row) => ({ ...row, title: group.title }))));

const weekday = (date) => formatDate(`${date}T00:00:00Z`, { weekday: 'long', timeZone: 'UTC' });
const dateText = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const timeText = (paper) => [paper.starts_at?.slice(0, 5), paper.minutes && t('education_exams.paper.minutes_value', { minutes: formatNumber(paper.minutes) })].filter(Boolean).join(' · ');

function printPage() {
    window.print();
}

// Rooms and invigilators of one paper.
const dialog = reactive({ open: false, paper: null });
function edit(paper) {
    Object.assign(dialog, { open: true, paper });
}
function saved() {
    dialog.open = false;
    record.reload();
}
function conflict() {
    dialog.open = false;
    toast.info(t('education_exams.routine.conflict_reloaded'));
    record.reload();
}
const dialogSections = computed(() => (data.value?.sections ?? []).filter((section) => section.level_id === dialog.paper?.level_id));
</script>

<template>
    <PageFrame guide="education_exams.guide.routine" :title="data ? t('education_exams.routine.title_of', { name: textIn(data.exam.name) }) : t('education_exams.routine.title')" :description="t('education_exams.routine.text')" :resource="record"
        :empty="{ when: data && !papers.length, icon: CalendarDays, title: t('education_exams.routine.empty'), text: t('education_exams.routine.empty_text') }" width="full">
        <template #before>
            <RouterLink :to="{ name: 'exams-exam', params: { id: route.params.id } }" class="inline-flex items-center gap-1.5 text-[13px] font-medium text-muted hover:text-fg">
                <ArrowLeft class="size-4 rtl:rotate-180" aria-hidden="true" />{{ t('education_exams.routine.back') }}
            </RouterLink>
        </template>
        <template #actions>
            <AppButton :icon="Printer" :disabled="!papers.length" @click="printPage">{{ t('education_exams.routine.print') }}</AppButton>
        </template>

        <template v-if="data && papers.length">
            <div class="mb-4 flex gap-1.5 overflow-x-auto print:hidden" role="radiogroup" :aria-label="t('education_exams.routine.views')">
                <button v-for="key in VIEWS" :key="key" type="button" role="radio" :aria-checked="view === key"
                    class="min-h-10 shrink-0 rounded-lg px-4 py-2 text-[13.5px] font-medium ring-1 transition-colors"
                    :class="view === key ? 'bg-brand text-brand-fg ring-brand' : 'bg-surface text-fg-2 ring-line hover:bg-subtle'" @click="pick(key)">
                    {{ t(`education_exams.routine.by_${key}`) }}
                </button>
            </div>

            <div class="space-y-5">
                <section v-for="group in dated" :key="`d-${group.key}`" class="card break-inside-avoid">
                    <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ group.title }}</h2></header>
                    <ul class="divide-y divide-line">
                        <li v-for="(entry, index) in group.rows" :key="`${entry.paper.id}-${index}`" class="flex flex-wrap items-start gap-x-4 gap-y-1 px-5 py-3">
                            <div class="w-36 shrink-0">
                                <p class="text-[13.5px] font-medium text-fg">{{ weekday(entry.paper.sits_on) }}</p>
                                <p class="text-[12.5px] text-muted">{{ dateText(entry.paper.sits_on) }}</p>
                                <p class="tabular text-[12.5px] text-muted">{{ timeText(entry.paper) }}</p>
                                <p v-if="entry.paper.holiday" class="mt-1 inline-flex rounded-md bg-warn-soft px-1.5 py-0.5 text-[11.5px] font-medium text-warn ring-1 ring-inset ring-warn/25">
                                    {{ t('education_exams.routine.on_holiday', { name: textIn(entry.paper.holiday) }) }}
                                </p>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="text-[14px] font-medium text-fg">{{ subjectName(subject(entry.paper)) }}</p>
                                <p v-if="view !== 'class'" class="text-[12.5px] text-muted">{{ entry.level }}</p>
                                <p v-if="!entry.lines.length" class="text-[12.5px] text-faint">{{ t('education_exams.routine.no_room') }}</p>
                                <p v-for="(item, at) in entry.lines" :key="at" class="text-[12.5px] text-fg-2">
                                    {{ item.section }}<template v-if="item.room"> · {{ t('education_exams.routine.room_value', { room: item.room }) }}</template>
                                    <template v-if="item.who"> · {{ t('education_exams.routine.invigilators', { names: item.who }) }}</template>
                                    <span v-else class="text-faint"> · {{ t('education_exams.routine.no_invigilator') }}</span>
                                </p>
                            </div>
                            <AppButton v-if="data.can_manage" class="print:hidden" size="sm" :icon="DoorOpen" @click="edit(entry.paper)">{{ t('education_exams.routine.rooms_button') }}</AppButton>
                        </li>
                    </ul>
                </section>

                <section v-if="undated.length" class="card">
                    <header class="border-b border-line px-5 py-3">
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('education_exams.routine.no_date') }}</h2>
                        <p class="text-[12.5px] text-muted print:hidden">{{ t('education_exams.routine.no_date_hint') }}</p>
                    </header>
                    <ul class="divide-y divide-line">
                        <li v-for="entry in undated" :key="`${entry.paper.id}-${entry.group}`" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="text-[14px] font-medium text-fg">{{ subjectName(subject(entry.paper)) }}</p>
                                <p class="text-[12.5px] text-muted">{{ entry.level }}</p>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>
        </template>

        <RoomsDialog v-if="data?.can_manage" :open="dialog.open" :exam-id="route.params.id" :paper="dialog.paper" :subject="dialog.paper ? subject(dialog.paper) : null"
            :sections="dialogSections" :from-timetable="data.rooms_from_timetable" :rooms="data.rooms ?? []" :teachers="data.teachers ?? []" @close="dialog.open = false" @saved="saved" @conflict="conflict" />
    </PageFrame>
</template>
