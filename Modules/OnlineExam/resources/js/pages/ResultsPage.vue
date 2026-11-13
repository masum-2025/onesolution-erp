<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, BarChart3, ClipboardCheck, FileOutput } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppDrawer, EmptyState, ErrorState, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';
import { attemptTone, centiInput, marksText, nameOf, toCenti } from '../lib';
import PaperReview from '../components/PaperReview.vue';

/**
 * A test's results: every student of its sections, the try that counts
 * (rule: best, last or first) and how many still wait. Open a try to see
 * each answer and give marks to short answers. With Exams on, send the
 * marks into an exam paper part. Ends tries whose time is over first.
 */
const route = useRoute();
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();
const view = useResource(() => api.results(route.params.id));
const rows = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const test = computed(() => meta.value.test ?? null);

const counted = (row) => row.attempts.find((attempt) => attempt.id === row.counted_id) ?? null;
const latest = (row) => row.attempts[row.attempts.length - 1] ?? null;
const shown = (row) => counted(row) ?? latest(row);

// One try in a drawer, with marks for short answers.
const drawer = ref(false);
const attempt = useResource((id) => (id ? api.attempt(id) : Promise.resolve(null)), { immediate: false });
const marks = ref({});
const saving = ref(false);
async function openAttempt(id) {
    drawer.value = true;
    marks.value = {};
    await attempt.reload(id);
    for (const item of attempt.data.value?.data?.paper ?? []) {
        if (item.type === 'short' && item.answer) marks.value[item.question_id] = centiInput(item.awarded_centi);
    }
}
const marking = computed(() => setup.can('mark') || test.value?.may_change !== false);
const typed = computed(() => Object.entries(marks.value).filter(([, value]) => String(value).trim() !== '').map(([question_id, value]) => ({ question_id, marks_centi: toCenti(value) })));
async function saveMarks() {
    const current = attempt.data.value.data;
    if (typed.value.some((row) => row.marks_centi === null)) {
        toast.error(t('online_exam.questions.marks_bad'));
        return;
    }
    saving.value = true;
    try {
        await api.mark(current.id, typed.value, current.version);
        toast.success(t('online_exam.review.marked'));
        await attempt.reload(current.id);
        view.reload();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('online_exam.conflict') : error.message);
        if (error.code === 'version_conflict') attempt.reload(current.id);
    } finally {
        saving.value = false;
    }
}

// Sending the marks to an exam paper part.
const sendOpen = ref(false);
const parts = useResource(() => api.examParts(route.params.id), { immediate: false });
const partId = ref('');
const sending = ref(false);
function openSend() {
    partId.value = '';
    sendOpen.value = true;
    parts.reload();
}
async function send() {
    sending.value = true;
    try {
        const result = await api.sendToPaper(route.params.id, partId.value);
        toast.success(result.message);
        sendOpen.value = false;
        view.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        sending.value = false;
    }
}

const exported = computed(() => ({
    module: 'online_exam',
    page: 'online_exam.results',
    columns: [
        { key: 'roll', label: t('online_exam.results.roll'), value: (row) => row.student.roll ?? '' },
        { key: 'name', label: t('online_exam.results.student'), value: (row) => row.student.name },
        { key: 'section', label: t('online_exam.results.section'), value: (row) => meta.value.sections?.[row.student.section_id]?.name ?? '' },
        { key: 'tries', label: t('online_exam.results.tries'), value: (row) => row.attempts.length },
        { key: 'score', label: t('online_exam.results.score'), value: (row) => (counted(row) ? marksText(counted(row).score_centi) : '') },
        { key: 'result', label: t('online_exam.results.result'), value: (row) => (counted(row) ? t(counted(row).passed ? 'online_exam.results.passed' : 'online_exam.results.failed') : '') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="online_exam.guide.results" :guide-settings="{ name: 'module-settings', params: { module: 'online_exam' } }" :title="test ? test.title : t('online_exam.results.title')" :description="test ? t('online_exam.results.text', { subject: nameOf(meta.subjects?.[test.subject_id]?.name), marks: marksText(test.full_marks_centi) }) : ''" width="full" :export="exported">
        <template #actions>
            <AppButton :icon="ArrowLeft" :to="{ name: 'online-tests' }">{{ t('online_exam.tests.title') }}</AppButton>
            <AppButton v-if="setup.can('mark') && setup.data.value?.exams_link" variant="primary" :icon="FileOutput" @click="openSend">{{ t('online_exam.results.send') }}</AppButton>
        </template>

        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="6" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else>
            <div class="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-5">
                <div v-for="key in ['students', 'started', 'in_progress', 'to_mark', 'passed']" :key="key" class="card p-3">
                    <p class="text-[12px] text-muted">{{ t(`online_exam.results.counts.${key}`) }}</p>
                    <p class="tabular text-[20px] font-semibold text-fg">{{ formatNumber(meta.counts?.[key] ?? 0) }}</p>
                </div>
            </div>
            <div v-if="!rows.length" class="card">
                <EmptyState :icon="BarChart3" :title="t('online_exam.results.empty_title')" :text="t('online_exam.results.empty_text')" />
            </div>
            <div v-else class="card overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="text-start text-[12px] text-muted">
                        <tr class="border-b border-line">
                            <th class="px-3 py-2 text-start font-medium">{{ t('online_exam.results.roll') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('online_exam.results.student') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('online_exam.results.section') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('online_exam.results.score') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('online_exam.results.status') }}</th>
                            <th class="px-3 py-2"><span class="sr-only">{{ t('online_exam.results.open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.student.id" class="border-b border-line last:border-0">
                            <td class="tabular px-3 py-2">{{ row.student.roll ? formatNumber(Number(row.student.roll)) : '—' }}</td>
                            <td class="px-3 py-2 font-medium text-fg">{{ row.student.name }}</td>
                            <td class="px-3 py-2 text-fg-2">{{ meta.sections?.[row.student.section_id]?.name }}</td>
                            <td class="tabular px-3 py-2">
                                <template v-if="counted(row)">{{ t('online_exam.review.got', { got: marksText(counted(row).score_centi), of: marksText(counted(row).full_centi) }) }}</template>
                                <template v-else>—</template>
                                <span v-if="row.attempts.length > 1" class="ms-1 text-[11.5px] text-muted">{{ t('online_exam.results.tries_n', { n: formatNumber(row.attempts.length) }) }}</span>
                            </td>
                            <td class="px-3 py-2">
                                <AppBadge v-if="!shown(row)">{{ t('online_exam.results.not_started') }}</AppBadge>
                                <AppBadge v-else-if="counted(row)" :tone="counted(row).passed ? 'ok' : 'bad'">{{ t(counted(row).passed ? 'online_exam.results.passed' : 'online_exam.results.failed') }}</AppBadge>
                                <AppBadge v-else :tone="attemptTone(shown(row).status)">{{ t(`online_exam.attempt_statuses.${shown(row).status}`) }}</AppBadge>
                            </td>
                            <td class="px-3 py-2 text-end">
                                <AppButton v-if="shown(row) && shown(row).status !== 'in_progress'" size="sm" :icon="ClipboardCheck" @click="openAttempt(shown(row).id)">{{ shown(row).status === 'marking' ? t('online_exam.results.mark') : t('online_exam.results.open') }}</AppButton>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <AppDrawer :open="drawer" :title="attempt.data.value?.data?.student?.name ?? t('online_exam.results.attempt')" width="sm:max-w-[680px]" @close="drawer = false">
            <SkeletonRows v-if="attempt.loading.value" :rows="4" />
            <ErrorState v-else-if="attempt.error.value" :error="attempt.error.value" @retry="attempt.reload(attempt.data.value?.data?.id)" />
            <template v-else-if="attempt.data.value">
                <p class="mb-3 text-[13px] text-fg-2">
                    {{ t('online_exam.results.attempt_line', { n: formatNumber(attempt.data.value.data.number) }) }} ·
                    <template v-if="attempt.data.value.data.score_centi !== null">{{ t('online_exam.review.got', { got: marksText(attempt.data.value.data.score_centi), of: marksText(attempt.data.value.data.full_centi) }) }}</template>
                    <template v-else>{{ t('online_exam.review.waiting') }}</template>
                    <template v-if="attempt.data.value.data.finished_by === 'time'"> · {{ t('online_exam.results.by_time') }}</template>
                </p>
                <PaperReview v-model:marks="marks" :paper="attempt.data.value.data.paper" :markable="marking" />
                <div v-if="marking && Object.keys(marks).length" class="sticky bottom-0 mt-4 flex justify-end bg-surface py-3">
                    <AppButton variant="primary" :loading="saving" :disabled="!typed.length" @click="saveMarks">{{ t('online_exam.review.save_marks') }}</AppButton>
                </div>
            </template>
        </AppDrawer>

        <AppDialog :open="sendOpen" :icon="FileOutput" :title="t('online_exam.results.send')" :description="t('online_exam.results.send_text')" @close="sendOpen = false">
            <SkeletonRows v-if="parts.loading.value" :rows="2" />
            <ErrorState v-else-if="parts.error.value" :error="parts.error.value" @retry="parts.reload()" />
            <p v-else-if="!(parts.data.value?.data ?? []).length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('online_exam.results.no_parts') }}</p>
            <div v-else class="space-y-2">
                <label v-for="part in parts.data.value.data" :key="part.id" class="flex items-center gap-2 rounded-lg border border-line px-3 py-2 text-[13px]">
                    <input v-model="partId" type="radio" name="part" :value="part.id" class="size-4" />
                    <span>{{ nameOf(part.exam) }} · {{ part.code }} {{ nameOf(part.name) }} ({{ t('online_exam.words.marks', { marks: marksText(part.full_marks_centi) }) }})</span>
                </label>
                <p class="text-[12.5px] text-muted">{{ t('online_exam.results.send_note') }}</p>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="sendOpen = false">{{ t('core.actions.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="sending" :disabled="!partId" @click="send">{{ t('online_exam.results.send_now') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
