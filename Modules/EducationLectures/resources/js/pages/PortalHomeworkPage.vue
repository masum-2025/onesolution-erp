<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { NotebookPen, UserX } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalClassworkApi } from '../api';
import LectureCard from '../components/LectureCard.vue';
import AnswerBox from '../components/AnswerBox.vue';
import ListPager from '../components/ListPager.vue';

/**
 * Homework in the client's portal: what is still to do (due soonest
 * first), what is done, with the teacher's marks and comment. The student
 * answers here with text and files; a parent opening it from a child's
 * record reads only.
 */
const route = useRoute();
const show = ref('pending');
const page = ref(1);
const view = useResource(() => portalClassworkApi.homework(route.params.record || null, { show: show.value, page: page.value }));
watch(() => route.params.record, () => {
    page.value = 1;
    view.reload();
});
watch(page, () => view.reload());
watch(show, () => {
    if (page.value === 1) view.reload();
    else page.value = 1;
});

const rows = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const tabs = computed(() => [
    { key: 'pending', label: meta.value.pending ? t('education_lectures.portal_homework.tabs.pending_count', { count: formatNumber(meta.value.pending) }) : t('education_lectures.portal_homework.tabs.pending') },
    { key: 'done', label: t('education_lectures.portal_homework.tabs.done') },
    { key: 'all', label: t('education_lectures.portal_homework.tabs.all') },
]);
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

// The answer box sends back the saved answer; put it on its homework.
function answered(homework, submission) {
    if (submission) homework.submission = submission;
    else view.reload();
}
</script>

<template>
    <PageFrame guide="education_lectures.guide.portal_homework" :title="t('education_lectures.portal_homework.title')" :description="meta.student ? t('education_lectures.portal_homework.text', { name: meta.student.name }) : ''" width="full">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="5" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('education_lectures.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else>
            <div class="mb-4 overflow-x-auto"><AppTabs v-model="show" :tabs="tabs" :label="t('education_lectures.portal_homework.title')" /></div>
            <div v-if="!rows.length" class="card">
                <EmptyState :icon="NotebookPen" :title="t(`education_lectures.portal_homework.empty.${show}`)" />
            </div>
            <div v-else class="space-y-3">
                <LectureCard v-for="homework in rows" :key="homework.id" :lecture="homework" :names="meta" :show-section="false" date-field="given_on">
                    <template #when>
                        · <span :class="homework.past_due && !homework.submission ? 'font-medium text-warn' : ''">{{ t('education_lectures.homework.due', { date: day(homework.due_on) }) }}</span>
                    </template>
                    <template #after>
                        <AnswerBox :homework="homework" :may-answer="meta.may_submit" :late-allowed="meta.late_allowed" :limits="meta" @changed="(data) => answered(homework, data)" />
                    </template>
                </LectureCard>
                <ListPager :page="page" :pages="meta.last_page ?? 1" @go="(to) => (page = to)" />
            </div>
        </template>
    </PageFrame>
</template>
