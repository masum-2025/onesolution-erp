<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { AlertTriangle, BarChart3, ChevronRight } from 'lucide-vue-next';
import { AppBadge, AppField, AppSwitch, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { lessonPlansApi } from '../api';
import { useLessonPlansSetup } from '../setup';
import { progressTone } from '../lib';
import ProgressBar from '../components/ProgressBar.vue';

/**
 * How far every section has gone in every subject of a session, for the
 * head: taught against where it should be by today, topics behind, who
 * teaches it and the last day something was taught. "Only behind" (the bell
 * opens it so) keeps the rows that need attention. A row opens its plan.
 */
const route = useRoute();
const router = useRouter();
const api = lessonPlansApi(currentOrganization().id);
const setup = useLessonPlansSetup();
const sessionId = ref(String(route.query.session_id ?? ''));
const levelId = ref(String(route.query.level_id ?? ''));
const behind = ref(route.query.behind === '1');
const view = useResource(() => api.progress({ session_id: sessionId.value || undefined, level_id: levelId.value || undefined, behind: behind.value ? 1 : undefined }));
watch([sessionId, levelId, behind], () => {
    router.replace({ query: { ...(sessionId.value ? { session_id: sessionId.value } : {}), ...(levelId.value ? { level_id: levelId.value } : {}), ...(behind.value ? { behind: '1' } : {}) } });
    view.reload();
});

const rows = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const totals = computed(() => meta.value.totals ?? {});
const sectionName = (row) => `${textIn(meta.value.levels?.[row.level_id]?.name)} · ${meta.value.sections?.[row.section_id]?.name ?? ''}`;
const subjectName = (row) => [meta.value.subjects?.[row.subject_id]?.code, textIn(meta.value.subjects?.[row.subject_id]?.name)].filter(Boolean).join(' · ');
const open = (row) => router.push({ name: 'lesson-plans-plan', query: { section_id: row.section_id, subject_id: row.subject_id } });
const tiles = computed(() => [
    { key: 'rows', value: totals.value.rows ?? 0 },
    { key: 'done', value: totals.value.topics ? Math.floor(((totals.value.done ?? 0) * 100) / totals.value.topics) : 0, percent: true },
    { key: 'behind_rows', value: totals.value.behind_rows ?? 0, tone: totals.value.behind_rows ? 'text-bad' : '' },
    { key: 'without_syllabus', value: totals.value.without_syllabus ?? 0, tone: totals.value.without_syllabus ? 'text-warn' : '' },
]);

const exported = computed(() => ({
    module: 'lesson_plans',
    page: 'lesson_plans.progress',
    columns: [
        { key: 'section', label: t('lesson_plans.fields.section'), value: sectionName },
        { key: 'subject', label: t('lesson_plans.fields.subject'), value: subjectName },
        { key: 'teachers', label: t('lesson_plans.fields.teachers'), value: (row) => row.teachers.join(', ') },
        { key: 'topics', label: t('lesson_plans.fields.topics'), type: 'number' },
        { key: 'done', label: t('lesson_plans.progress.done'), type: 'number' },
        { key: 'done_percent', label: t('lesson_plans.progress.done_percent'), type: 'number' },
        { key: 'due_percent', label: t('lesson_plans.progress.due_percent'), type: 'number' },
        { key: 'behind', label: t('lesson_plans.progress.behind'), type: 'number' },
        { key: 'last_taught_on', label: t('lesson_plans.progress.last_taught'), type: 'date' },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame
        guide="lesson_plans.guide.progress"
        :guide-settings="{ name: 'module-settings', params: { module: 'lesson_plans' } }"
        :title="t('lesson_plans.progress.title')"
        :description="meta.session ? t('lesson_plans.progress.text', { session: textIn(meta.session.name), today: formatDate(meta.today) }) : t('lesson_plans.progress.text_plain')"
        width="full"
        :export="exported"
    >
        <div class="mb-4 grid gap-3 print:hidden sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.session')">
                <select :id="id" v-model="sessionId" class="field-input">
                    <option value="">{{ t('lesson_plans.progress.open_session') }}</option>
                    <option v-for="row in setup.sessions.value" :key="row.id" :value="row.id">{{ textIn(row.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.class')">
                <select :id="id" v-model="levelId" class="field-input">
                    <option value="">{{ t('lesson_plans.progress.all_classes') }}</option>
                    <option v-for="row in setup.levels.value" :key="row.id" :value="row.id">{{ textIn(row.name) }}</option>
                </select>
            </AppField>
            <AppSwitch v-model="behind" show-label :label="t('lesson_plans.progress.only_behind')" class="pb-2" />
        </div>

        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="6" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <template v-else-if="view.data.value">
            <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div v-for="tile in tiles" :key="tile.key" class="card p-4">
                    <p class="text-[12.5px] text-muted">{{ t(`lesson_plans.progress.tiles.${tile.key}`) }}</p>
                    <p class="mt-1 text-[22px] font-semibold tabular" :class="tile.tone">{{ formatNumber(tile.value) }}<span v-if="tile.percent">%</span></p>
                </div>
            </div>

            <section v-if="!rows.length" class="card">
                <EmptyState
                    :icon="behind ? AlertTriangle : BarChart3"
                    :title="behind ? t('lesson_plans.progress.none_behind_title') : t('lesson_plans.progress.empty_title')"
                    :text="behind ? t('lesson_plans.progress.none_behind_text') : t('lesson_plans.progress.empty_text')"
                />
            </section>
            <section v-else class="card overflow-x-auto">
                <table class="w-full text-[13.5px]">
                    <thead class="bg-subtle text-start text-[12.5px] text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ t('lesson_plans.fields.section') }}</th>
                            <th class="px-4 py-2 text-start font-medium">{{ t('lesson_plans.fields.subject') }}</th>
                            <th class="hidden px-4 py-2 text-start font-medium md:table-cell">{{ t('lesson_plans.fields.teachers') }}</th>
                            <th class="px-4 py-2 text-start font-medium">{{ t('lesson_plans.progress.how_far') }}</th>
                            <th class="hidden px-4 py-2 text-start font-medium sm:table-cell">{{ t('lesson_plans.progress.last_taught') }}</th>
                            <th class="w-8 print:hidden"><span class="sr-only">{{ t('lesson_plans.actions.open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="row in rows" :key="`${row.section_id}-${row.subject_id}`" class="cursor-pointer hover:bg-subtle/60" tabindex="0" @click="open(row)" @keydown.enter="open(row)">
                            <td class="px-4 py-2.5 font-medium text-fg">{{ sectionName(row) }}</td>
                            <td class="px-4 py-2.5">{{ subjectName(row) }}</td>
                            <td class="hidden px-4 py-2.5 text-fg-2 md:table-cell">{{ row.teachers.join(', ') || '—' }}</td>
                            <td class="px-4 py-2.5">
                                <AppBadge v-if="!row.syllabus_id" tone="warn">{{ t('lesson_plans.progress.no_syllabus') }}</AppBadge>
                                <AppBadge v-else-if="!row.topics" tone="neutral">{{ t('lesson_plans.progress.no_topics') }}</AppBadge>
                                <div v-else class="flex flex-wrap items-center gap-2">
                                    <ProgressBar :done="row.done_percent" :due="row.due_percent" :tone="progressTone(row)" />
                                    <AppBadge v-if="row.behind" tone="bad">{{ t('lesson_plans.plan.behind_n', { n: formatNumber(row.behind) }) }}</AppBadge>
                                </div>
                            </td>
                            <td class="hidden px-4 py-2.5 tabular text-fg-2 sm:table-cell">{{ row.last_taught_on ? formatDate(row.last_taught_on) : '—' }}</td>
                            <td class="px-2 print:hidden"><ChevronRight class="size-4 text-muted rtl:rotate-180" aria-hidden="true" /></td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>
    </PageFrame>
</template>
