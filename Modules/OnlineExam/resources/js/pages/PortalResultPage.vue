<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Hourglass, Trophy } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalExamApi } from '../api';
import { marksText } from '../lib';
import PaperReview from '../components/PaperReview.vue';

/**
 * A finished try in the portal: the score and pass or fail, then each
 * question with the answer given and its marks; the right answers and
 * explanations once the test allows (never, after it closes, or at once).
 * A short answer waits for the teacher. A parent sees it when the school allows.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalExamApi.attempt(route.params.attempt, record.value));
const data = computed(() => view.data.value?.data ?? null);
</script>

<template>
    <PageFrame guide="online_exam.guide.result" :title="data?.test?.title ?? t('online_exam.result.title')" :description="data?.finished_at ? t('online_exam.result.finished', { when: formatDateTime(data.finished_at) }) : ''" width="md">
        <template #actions>
            <AppButton :icon="ArrowLeft" :to="{ name: 'online-tests-portal', params: { record: record ?? undefined } }">{{ t('online_exam.portal.title') }}</AppButton>
        </template>
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="4" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else-if="data">
            <section class="card mb-4 flex flex-wrap items-center gap-4 p-5">
                <component :is="data.status === 'marked' ? Trophy : Hourglass" class="size-8 text-brand" aria-hidden="true" />
                <div>
                    <p v-if="data.status === 'marked' && data.score_centi !== null" class="tabular text-[24px] font-semibold text-fg">{{ t('online_exam.review.got', { got: marksText(data.score_centi), of: marksText(data.full_centi) }) }}</p>
                    <p v-else-if="data.status === 'marking'" class="text-[15px] font-medium text-fg">{{ t('online_exam.result.waiting') }}</p>
                    <p v-else class="text-[15px] font-medium text-fg">{{ t('online_exam.result.hidden') }}</p>
                    <AppBadge v-if="data.passed !== null && data.passed !== undefined" :tone="data.passed ? 'ok' : 'bad'">{{ t(data.passed ? 'online_exam.results.passed' : 'online_exam.results.failed') }}</AppBadge>
                </div>
            </section>
            <p v-if="data.status !== 'in_progress' && data.paper?.length && !data.answers_shown" class="mb-3 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg-2">{{ t('online_exam.result.answers_later') }}</p>
            <PaperReview v-if="data.status !== 'in_progress' && data.paper?.length" :paper="data.paper" />
            <div v-else-if="data.status === 'in_progress'" class="card">
                <EmptyState :icon="Hourglass" :title="t('online_exam.result.in_progress')" />
            </div>
        </template>
    </PageFrame>
</template>
