<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Check, CloudOff, FileText, RotateCcw, Users } from 'lucide-vue-next';
import { CountInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { homeworkApi } from '../api';
import { sendOrKeep } from '../actions';
import { answerTone, sizeText } from '../lib';

/**
 * Checking one homework: every student of the section, their answer
 * (text and files, late or not) and, on the same row, the marks and a
 * comment, or "do it again". Each check names the version it read, so an
 * answer someone else checked meanwhile is never overwritten. Without a
 * network the check is kept on the phone (Offline mode) and sent later.
 */
const route = useRoute();
const api = homeworkApi(currentOrganization().id);

const state = reactive({ loading: true, error: null });
const rows = ref([]);
const homework = ref(null);
const drafts = reactive({}); // submission id -> { marks, comment }
const kept = reactive({}); // submission id -> true once queued offline
const busy = ref(null);
const show = ref('to_check');

async function load() {
    state.loading = true;
    state.error = null;
    try {
        const { data, meta } = await api.submissions(route.params.id);
        rows.value = data;
        homework.value = meta.homework;
        for (const row of data) {
            if (row.submission) drafts[row.submission.id] = { marks: row.submission.marks, comment: row.submission.comment ?? '' };
        }
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
watch(() => route.params.id, load, { immediate: true });

const counts = computed(() => ({
    to_check: rows.value.filter((row) => row.submission?.status === 'submitted').length,
    answered: rows.value.filter((row) => row.submission).length,
    missing: rows.value.filter((row) => !row.submission).length,
}));
const tabs = computed(() => ['to_check', 'answered', 'missing', 'all'].map((key) => ({
    key, label: key === 'all' ? t('education_lectures.check.tabs.all') : t(`education_lectures.check.tabs.${key}`, { count: formatNumber(counts.value[key]) }),
})));
const shown = computed(() => rows.value.filter((row) => ({
    to_check: row.submission?.status === 'submitted', answered: !!row.submission, missing: !row.submission, all: true,
}[show.value])));
const time = (iso) => formatDate(iso, { dateStyle: 'medium', timeStyle: 'short' });

async function save(row, redo = false) {
    const answer = row.submission;
    const draft = drafts[answer.id];
    const body = { marks: redo ? null : (draft.marks ?? null), comment: draft.comment.trim() || null, redo, base_version: answer.version };
    busy.value = answer.id;
    try {
        const sent = await sendOrKeep(() => api.check(route.params.id, answer.id, body), 'education_lectures.homework_checks', { homework_id: route.params.id, submission_id: answer.id, ...body });
        if (sent.sent) {
            row.submission = sent.result.data;
            toast.success(t(redo ? 'education_lectures.check.sent_back' : 'education_lectures.check.saved', { name: row.student.name }));
        } else {
            kept[answer.id] = true;
            toast.success(t('education_lectures.offline.kept'));
        }
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('education_lectures.check.conflict', { name: row.student.name }));
            load();
            return;
        }
        toast.error(error.errors?.marks?.[0] ?? error.message);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <PageFrame guide="education_lectures.guide.check" :title="homework ? t('education_lectures.check.title_of', { title: homework.title }) : t('education_lectures.check.title')" :description="homework?.full_marks ? t('education_lectures.homework.marks_of', { marks: formatNumber(homework.full_marks) }) : t('education_lectures.check.no_marks')" width="lg">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'homework-list' }">{{ t('education_lectures.check.back') }}</AppButton>
        </template>

        <SkeletonRows v-if="state.loading && !rows.length" :rows="6" />
        <ErrorState v-else-if="state.error" :error="state.error" @retry="load" />
        <template v-else>
            <div class="mb-4 overflow-x-auto"><AppTabs v-model="show" :tabs="tabs" :label="t('education_lectures.check.title')" /></div>
            <section v-if="!shown.length" class="card"><EmptyState :icon="Users" :title="t(`education_lectures.check.empty.${show}`)" /></section>
            <ul v-else class="space-y-3">
                <li v-for="row in shown" :key="row.student.id" class="card p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="tabular grid size-9 shrink-0 place-items-center rounded-full bg-subtle text-[13px] font-semibold text-fg-2" :title="t('education_lectures.check.roll')">{{ row.student.roll ? formatNumber(row.student.roll) : '–' }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[14px] font-medium text-fg">{{ row.student.name }}</span>
                            <span v-if="row.submission" class="block text-[12px] text-muted">{{ t('education_lectures.check.sent_at', { time: time(row.submission.submitted_at) }) }}</span>
                        </span>
                        <AppBadge v-if="row.submission?.is_late" tone="warn">{{ t('education_lectures.check.late') }}</AppBadge>
                        <AppBadge v-if="row.submission" :tone="answerTone(row.submission.status)" dot>{{ t(`education_lectures.answer_statuses.${row.submission.status}`) }}</AppBadge>
                        <AppBadge v-else tone="neutral">{{ t('education_lectures.check.not_answered') }}</AppBadge>
                    </div>

                    <template v-if="row.submission">
                        <p v-if="row.submission.body" class="mt-3 whitespace-pre-line break-words rounded-lg bg-subtle px-3 py-2 text-[13.5px] leading-relaxed text-fg-2">{{ row.submission.body }}</p>
                        <div v-if="row.submission.files.length" class="mt-2 flex flex-wrap gap-2">
                            <a v-for="file in row.submission.files" :key="file.id" :href="file.url" class="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 py-1.5 text-[12.5px] text-fg hover:border-brand/40" :aria-label="t('education_lectures.card.download', { name: file.name })">
                                <FileText class="size-4 shrink-0 text-brand-text" aria-hidden="true" />
                                <span class="truncate">{{ file.name }}</span>
                                <span class="tabular shrink-0 text-faint">{{ sizeText(file.size_bytes, formatNumber) }}</span>
                            </a>
                        </div>

                        <p v-if="kept[row.submission.id]" class="mt-3 inline-flex items-center gap-1.5 rounded-lg bg-warn-soft px-3 py-1.5 text-[12.5px] text-warn">
                            <CloudOff class="size-4" aria-hidden="true" />{{ t('education_lectures.offline.waiting') }}
                        </p>
                        <div v-else class="mt-3 grid gap-2 sm:grid-cols-[8rem_1fr_auto] sm:items-end">
                            <label class="block">
                                <span class="mb-1 block text-[12px] font-medium text-fg-2">{{ t('education_lectures.check.marks') }}</span>
                                <CountInput v-model="drafts[row.submission.id].marks" :min="0" :max="homework?.full_marks ?? 0" :disabled="!homework?.full_marks" :aria-label="t('education_lectures.check.marks_for', { name: row.student.name })" />
                            </label>
                            <label class="block">
                                <span class="mb-1 block text-[12px] font-medium text-fg-2">{{ t('education_lectures.check.comment') }}</span>
                                <input v-model="drafts[row.submission.id].comment" class="field-input" maxlength="1000" :placeholder="t('education_lectures.check.comment_hint')" :aria-label="t('education_lectures.check.comment_for', { name: row.student.name })" />
                            </label>
                            <span class="flex gap-2">
                                <AppButton variant="primary" :icon="Check" :loading="busy === row.submission.id" @click="save(row)">{{ t('education_lectures.check.save') }}</AppButton>
                                <AppButton variant="danger-soft" :icon="RotateCcw" :disabled="busy === row.submission.id" @click="save(row, true)">{{ t('education_lectures.check.redo') }}</AppButton>
                            </span>
                        </div>
                    </template>
                </li>
            </ul>
        </template>
    </PageFrame>
</template>
