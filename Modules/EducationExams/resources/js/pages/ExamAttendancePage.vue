<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, useRoute } from 'vue-router';
import { ArrowLeft, Check, CheckCheck, Eye, Save, Users, X } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { confirmAction } from '@/lib/dialogs';
import { newOpId } from '@/lib/billing';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { examsApi } from '../api';
import { subjectName } from '../labels';

/**
 * Who sat a paper, taken by its invigilator on a phone: each student present
 * or absent, "everyone present" to start, then save. Only the changed rows
 * travel, each with the version it was read at; if someone saved a student
 * meanwhile, theirs is kept and shown. Without a network the list is kept on
 * the phone (Offline mode) and sent when back.
 */
const route = useRoute();
const api = examsApi(currentOrganization().id);
const sectionId = computed(() => (typeof route.query.section === 'string' ? route.query.section : ''));

const state = reactive({ loading: true, error: null, data: null });
const info = ref(null); // the routine: subject, section and time for the title
const students = ref([]);
const loaded = ref({});
const saving = ref(false);

const canTake = computed(() => state.data?.can_take ?? false);
const paper = computed(() => info.value?.papers?.find((item) => item.id === route.params.paper) ?? null);
const subject = computed(() => (paper.value ? info.value.subjects?.[paper.value.subject_id] ?? null : null));
const section = computed(() => info.value?.sections?.find((item) => item.id === sectionId.value) ?? null);
const heading = computed(() => (paper.value
    ? t('education_exams.attendance.title_of', { subject: subjectName(subject.value), section: section.value ? section.value.name : '—' })
    : t('education_exams.attendance.title')));
const when = computed(() => {
    if (!paper.value?.sits_on) return '';
    const date = formatDate(`${paper.value.sits_on}T00:00:00Z`, { dateStyle: 'full', timeZone: 'UTC' });
    return [date, paper.value.starts_at?.slice(0, 5)].filter(Boolean).join(' · ');
});
const counts = computed(() => ({
    present: students.value.filter((student) => student.present === true).length,
    absent: students.value.filter((student) => student.present === false).length,
    open: students.value.filter((student) => student.present === null).length,
}));
const changed = computed(() => students.value.filter((student) => student.present !== null && student.present !== loaded.value[student.id]));

function take(data) {
    state.data = data;
    students.value = data.students.map((student) => ({ ...student }));
    loaded.value = Object.fromEntries(data.students.map((student) => [student.id, student.present]));
}

async function load() {
    state.loading = true;
    state.error = null;
    try {
        const [sittings, routine] = await Promise.all([
            api.sittings(route.params.id, route.params.paper, sectionId.value),
            api.routine(route.params.id).catch(() => null),
        ]);
        info.value = routine?.data ?? null;
        take(sittings.data);
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
watch(() => [route.params.id, route.params.paper, sectionId.value], load, { immediate: true });

function mark(student, present) {
    if (canTake.value) student.present = present;
}
function everyonePresent() {
    for (const student of students.value) student.present = true;
}

const rowsToSend = () => changed.value.map((student) => ({
    student_id: student.id, present: student.present, ...(student.version === null || student.version === undefined ? {} : { base_version: student.version }),
}));

async function save() {
    if (globalThis.navigator?.onLine === false) return keepOffline();
    saving.value = true;
    try {
        const { data } = await api.saveSittings(route.params.id, route.params.paper, { section_id: sectionId.value, op_id: newOpId(), rows: rowsToSend() });
        take({ ...state.data, students: data.students });
        if (data.conflicts?.length) toast.info(t('education_exams.attendance.conflicts', { count: formatNumber(data.conflicts.length) }));
        else toast.success(t('education_exams.attendance.saved', { count: formatNumber(data.saved) }));
    } catch (error) {
        if (error.code === 'network') return keepOffline();
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

async function keepOffline() {
    if (!offline.enabled) {
        toast.error(t('education_exams.attendance.offline_off'));
        return;
    }
    await enqueueOffline('education_exams.sittings', 'create', { exam_id: route.params.id, paper_id: route.params.paper, section_id: sectionId.value, rows: rowsToSend() });
    loaded.value = Object.fromEntries(students.value.map((student) => [student.id, student.present]));
    toast.success(t('education_exams.attendance.kept_offline'));
}

onBeforeRouteLeave(async () => {
    if (!changed.value.length) return true;
    return confirmAction({ title: t('education_exams.attendance.leave_title'), message: t('education_exams.attendance.leave_text'), confirmLabel: t('education_exams.attendance.leave'), danger: true });
});

const stateText = (student) => t(`education_exams.attendance.${student.present === true ? 'present' : student.present === false ? 'absent' : 'not_taken'}`);
</script>

<template>
    <PageFrame guide="education_exams.guide.attendance" :title="heading" :description="when" width="lg">
        <template #before>
            <RouterLink :to="{ name: 'exams-invigilation' }" class="inline-flex items-center gap-1.5 text-[13px] font-medium text-muted hover:text-fg">
                <ArrowLeft class="size-4 rtl:rotate-180" aria-hidden="true" />{{ t('education_exams.attendance.back') }}
            </RouterLink>
        </template>

        <div class="pb-24">
            <SkeletonRows v-if="state.loading && !state.data" :rows="8" />
            <ErrorState v-else-if="state.error" :error="state.error" @retry="load()" />
            <template v-else-if="state.data">
                <p v-if="!canTake" class="mb-3 flex items-center gap-2 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg-2" role="note">
                    <Eye class="size-4 shrink-0" aria-hidden="true" />{{ t('education_exams.attendance.read_only') }}
                </p>

                <div class="mb-3 flex flex-wrap items-center gap-1.5 rounded-xl bg-surface/95 p-2 shadow-xs ring-1 ring-line" aria-live="polite">
                    <span class="inline-flex items-center rounded-lg bg-ok-soft px-2 py-1 text-[12.5px] font-medium text-ok ring-1 ring-ok/25">{{ t('education_exams.attendance.present') }} {{ formatNumber(counts.present) }}</span>
                    <span class="inline-flex items-center rounded-lg bg-bad-soft px-2 py-1 text-[12.5px] font-medium text-bad ring-1 ring-bad/25">{{ t('education_exams.attendance.absent') }} {{ formatNumber(counts.absent) }}</span>
                    <span class="inline-flex items-center rounded-lg bg-subtle px-2 py-1 text-[12.5px] font-medium text-fg-2 ring-1 ring-line">{{ t('education_exams.attendance.not_taken') }} {{ formatNumber(counts.open) }}</span>
                    <AppButton v-if="canTake" class="ms-auto" size="sm" variant="ghost" :icon="CheckCheck" @click="everyonePresent">{{ t('education_exams.attendance.everyone_present') }}</AppButton>
                </div>

                <section v-if="!students.length" class="card"><EmptyState :icon="Users" :title="t('education_exams.attendance.empty')" /></section>
                <ul v-else class="card divide-y divide-line">
                    <li v-for="student in students" :key="student.id" class="flex items-center gap-3 px-3 py-2">
                        <span class="tabular grid size-9 shrink-0 place-items-center rounded-full bg-subtle text-[13px] font-semibold text-fg-2" :title="t('education_exams.attendance.roll')">{{ student.roll ? formatNumber(student.roll) : '–' }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[14px] font-medium text-fg">{{ student.name }}</span>
                            <span v-if="student.name_local" class="block truncate text-[12.5px] text-muted">{{ student.name_local }}</span>
                            <span class="sr-only">{{ t('education_exams.attendance.row_state', { name: student.name, state: stateText(student) }) }}</span>
                        </span>
                        <span class="flex shrink-0 gap-1.5" role="group" :aria-label="student.name">
                            <button type="button" class="inline-flex min-h-12 min-w-12 items-center justify-center gap-1 rounded-lg px-3 text-[13px] font-semibold ring-1 transition-colors" :disabled="!canTake"
                                :aria-pressed="student.present === true" :aria-label="t('education_exams.attendance.mark_present', { name: student.name })"
                                :class="student.present === true ? 'bg-ok-soft text-ok ring-ok/40' : 'bg-surface text-muted ring-line hover:bg-subtle'" @click="mark(student, true)">
                                <Check class="size-4" aria-hidden="true" /><span class="hidden sm:inline">{{ t('education_exams.attendance.present') }}</span>
                            </button>
                            <button type="button" class="inline-flex min-h-12 min-w-12 items-center justify-center gap-1 rounded-lg px-3 text-[13px] font-semibold ring-1 transition-colors" :disabled="!canTake"
                                :aria-pressed="student.present === false" :aria-label="t('education_exams.attendance.mark_absent', { name: student.name })"
                                :class="student.present === false ? 'bg-bad-soft text-bad ring-bad/40' : 'bg-surface text-muted ring-line hover:bg-subtle'" @click="mark(student, false)">
                                <X class="size-4" aria-hidden="true" /><span class="hidden sm:inline">{{ t('education_exams.attendance.absent') }}</span>
                            </button>
                        </span>
                    </li>
                </ul>

                <div v-if="canTake" class="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-surface/95 px-4 py-3 backdrop-blur lg:start-[272px]">
                    <div class="mx-auto flex max-w-6xl items-center gap-3">
                        <p class="min-w-0 flex-1 truncate text-[13px] text-muted">
                            {{ changed.length ? t('education_exams.attendance.changes', { count: formatNumber(changed.length) }) : t('education_exams.attendance.no_changes') }}
                        </p>
                        <AppButton variant="primary" size="lg" :icon="Save" :loading="saving" :disabled="!changed.length" @click="save">{{ t('education_exams.attendance.save') }}</AppButton>
                    </div>
                </div>
            </template>
        </div>
    </PageFrame>
</template>
