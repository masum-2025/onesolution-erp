<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ClipboardList, Play, UserX } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDateTime, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalExamApi } from '../api';
import { attemptTone, marksText, nameOf, stateTone } from '../lib';

/**
 * Online tests in the client's portal: open ones first, then upcoming and
 * done, each with its time, tries left and scores. The student starts or
 * goes on with a test here; a parent opening it from a child's record
 * sees the tests and, when the school allows, the scores.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalExamApi.list(record.value));
watch(record, () => view.reload());
const order = { in_progress: 0, open: 1, upcoming: 2, done: 3 };
const rows = computed(() => [...(view.data.value?.data ?? [])].sort((a, b) => order[a.state] - order[b.state]));
const meta = computed(() => view.data.value?.meta ?? {});
</script>

<template>
    <PageFrame guide="online_exam.guide.portal" :title="t('online_exam.portal.title')" :description="meta.student ? t('online_exam.portal.text', { name: meta.student.name }) : ''" width="full">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="4" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('online_exam.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="ClipboardList" :title="t('online_exam.portal.empty_title')" :text="t('online_exam.portal.empty_text')" />
        </div>
        <div v-else class="space-y-3">
            <article v-for="test in rows" :key="test.id" class="card p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h2 class="text-[15px] font-semibold text-fg">{{ test.title }}</h2>
                        <p class="text-[12.5px] text-muted">{{ nameOf(meta.subjects?.[test.subject_id]?.name) }}</p>
                    </div>
                    <AppBadge :tone="stateTone(test.state)">{{ t(`online_exam.portal.states.${test.state}`) }}</AppBadge>
                </div>
                <p class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-fg-2">
                    <span>{{ t('online_exam.tests.window', { opens: formatDateTime(test.opens_at), closes: formatDateTime(test.closes_at) }) }}</span>
                    <span>{{ t('online_exam.tests.minutes_n', { n: formatNumber(test.minutes) }) }}</span>
                    <span>{{ t('online_exam.tests.full_marks', { marks: marksText(test.full_marks_centi) }) }}</span>
                    <span>{{ t('online_exam.portal.tries_left', { n: formatNumber(test.attempts_left), max: formatNumber(test.max_attempts) }) }}</span>
                    <span v-if="test.negative_percent" class="text-warn">{{ t('online_exam.portal.negative', { n: formatNumber(test.negative_percent) }) }}</span>
                </p>
                <ul v-if="test.attempts.length" class="mt-2 space-y-1">
                    <li v-for="attempt in test.attempts" :key="attempt.id" class="flex flex-wrap items-center gap-2 text-[13px]">
                        <span class="text-muted">{{ t('online_exam.results.attempt_line', { n: formatNumber(attempt.number) }) }}</span>
                        <AppBadge v-if="attempt.status !== 'marked' || attempt.score_centi === null" :tone="attemptTone(attempt.status)">{{ t(`online_exam.attempt_statuses.${attempt.status}`) }}</AppBadge>
                        <template v-else>
                            <span class="tabular font-medium">{{ t('online_exam.review.got', { got: marksText(attempt.score_centi), of: marksText(attempt.full_centi) }) }}</span>
                            <AppBadge :tone="attempt.passed ? 'ok' : 'bad'">{{ t(attempt.passed ? 'online_exam.results.passed' : 'online_exam.results.failed') }}</AppBadge>
                            <AppBadge v-if="attempt.id === test.counted_id && test.attempts.length > 1" tone="outline">{{ t('online_exam.portal.counted') }}</AppBadge>
                        </template>
                        <AppButton v-if="attempt.status !== 'in_progress'" size="sm" variant="ghost" :to="{ name: 'online-test-result', params: { attempt: attempt.id, record: record ?? undefined } }">{{ t('online_exam.portal.see') }}</AppButton>
                    </li>
                </ul>
                <div v-if="meta.may_take && (test.state === 'open' || test.state === 'in_progress')" class="mt-3">
                    <AppButton variant="primary" :icon="Play" :to="{ name: 'online-test-take', params: { test: test.id } }">
                        {{ test.state === 'in_progress' ? t('online_exam.portal.continue') : t('online_exam.portal.start') }}
                    </AppButton>
                </div>
            </article>
        </div>
    </PageFrame>
</template>
