<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { BookOpen, CheckCircle2, Circle, EyeOff, UserX } from 'lucide-vue-next';
import { EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { portalLessonPlansApi } from '../api';
import ProgressBar from '../components/ProgressBar.vue';

/**
 * What was taught, in the client's portal: the topics of the last seven
 * days first, then each subject with how far it has gone and its lessons
 * with ticks (open one to see its topics). Read only. The school can turn it
 * off; then a plain note says so.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalLessonPlansApi.show(record.value));
watch(record, () => view.reload());
const data = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? {});
const subjects = computed(() => (data.value?.subjects ?? []).filter((subject) => subject.topics > 0));
</script>

<template>
    <PageFrame
        guide="lesson_plans.guide.portal"
        :title="t('lesson_plans.portal.title')"
        :description="meta.student ? t('lesson_plans.portal.text', { name: meta.student.name, section: meta.section }) : ''"
    >
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="5" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('lesson_plans.portal.no_student')" :text="view.error.value.message" />
        </section>
        <section v-else-if="view.error.value?.code === 'not_shared'" class="card">
            <EmptyState :icon="EyeOff" :title="t('lesson_plans.portal.not_shared_title')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else-if="data">
            <section class="card mb-4 p-4">
                <h2 class="mb-2 text-[15px] font-semibold">{{ t('lesson_plans.portal.this_week') }}</h2>
                <p v-if="!data.this_week.length" class="text-[13.5px] text-muted">{{ t('lesson_plans.portal.this_week_none') }}</p>
                <ul v-else class="space-y-2">
                    <li v-for="(item, index) in data.this_week" :key="index" class="flex items-start gap-2.5 rounded-lg bg-ok-soft/50 px-3 py-2 text-[13.5px]">
                        <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-ok" aria-hidden="true" />
                        <div class="min-w-0">
                            <p class="font-medium text-fg">{{ item.topic }}</p>
                            <p class="text-[12.5px] text-muted">
                                {{ textIn(item.subject) }}<template v-if="item.lesson"> · {{ item.lesson }}</template> · <span class="tabular">{{ formatDate(item.done_on) }}</span>
                            </p>
                            <p v-if="item.lecture || item.homework" class="text-[12.5px] text-fg-2">
                                <span v-if="item.lecture">{{ t('lesson_plans.plan.lecture_link', { title: item.lecture }) }}</span>
                                <span v-if="item.homework">{{ t('lesson_plans.plan.homework_link', { title: item.homework }) }}</span>
                            </p>
                        </div>
                    </li>
                </ul>
            </section>

            <h2 class="mb-2 text-[15px] font-semibold">{{ t('lesson_plans.portal.subjects') }}</h2>
            <section v-if="!subjects.length" class="card">
                <EmptyState :icon="BookOpen" :title="t('lesson_plans.portal.empty_title')" :text="t('lesson_plans.portal.empty_text')" />
            </section>
            <div v-else class="space-y-3">
                <section v-for="subject in subjects" :key="subject.id" class="card p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-[14.5px] font-semibold text-fg">{{ textIn(subject.name) }}</h3>
                        <span class="text-[12.5px] text-muted tabular">{{ t('lesson_plans.portal.done_of', { done: formatNumber(subject.done), of: formatNumber(subject.topics) }) }}</span>
                    </div>
                    <ProgressBar class="mt-2" :done="subject.done_percent" :due="0" tone="ok" :show-text="false" />
                    <details v-for="(lesson, index) in subject.lessons" :key="index" class="mt-2 rounded-lg border border-line px-3 py-2">
                        <summary class="cursor-pointer text-[13.5px] font-medium text-fg">
                            {{ formatNumber(index + 1) }}. {{ lesson.title }}
                            <span class="ms-1 text-[12px] font-normal text-muted tabular">({{ formatNumber(lesson.topics.filter((topic) => topic.done_on).length) }}/{{ formatNumber(lesson.topics.length) }})</span>
                        </summary>
                        <ul class="mt-1.5 space-y-1">
                            <li v-for="(topic, place) in lesson.topics" :key="place" class="flex items-center gap-2 text-[13px]">
                                <CheckCircle2 v-if="topic.done_on" class="size-4 shrink-0 text-ok" :aria-label="t('lesson_plans.states.done')" />
                                <Circle v-else class="size-4 shrink-0 text-muted" :aria-label="t('lesson_plans.portal.not_yet')" />
                                <span :class="topic.done_on ? 'text-fg' : 'text-fg-2'">{{ topic.title }}</span>
                                <span v-if="topic.done_on" class="text-[12px] text-muted tabular">{{ formatDate(topic.done_on) }}</span>
                            </li>
                        </ul>
                    </details>
                </section>
            </div>
        </template>
    </PageFrame>
</template>
