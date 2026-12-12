<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { CheckCircle2, Circle, Flag, KanbanSquare, Paperclip } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { appUrl } from '@/lib/basePath';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { progress, projectTone, taskTone } from '../lib';

/**
 * A client's projects in the company's portal: status, dates and how far
 * along each is (and, when the company shows them, its milestones and its
 * tasks). Read only;
 * the server sends only the clients linked to the member.
 */
const route = useRoute();
const resource = useResource(() => api('/api/portal/projects', { query: { client: route.params.id } }).then((response) => response.data));
const data = computed(() => resource.data.value);
const projects = computed(() => (data.value?.clients ?? []).flatMap((client) => client.projects.map((project) => ({ ...project, client: client.name }))));
const counts = (project) => ({ total: project.tasks_total, done: project.tasks_done });
</script>

<template>
    <PageFrame guide="projects.guide.portal" :title="t('projects.portal_page.title')" :description="data ? t('projects.portal_page.text', { org: data.organization }) : ''" width="md">
        <SkeletonRows v-if="resource.loading.value && !data" :rows="4" />
        <ErrorState v-else-if="resource.error.value" :error="resource.error.value" @retry="resource.reload()" />
        <template v-else-if="data">
            <EmptyState v-if="!projects.length" :icon="KanbanSquare" :title="t('projects.portal_page.empty_title')" :text="t('projects.portal_page.empty_text', { org: data.organization })" />
            <section v-for="project in projects" :key="project.id" class="card mb-4 p-5">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h2 class="text-[15px] font-semibold">{{ project.name }}</h2>
                        <p class="mt-0.5 text-[12.5px] text-muted">
                            <span class="font-mono" dir="ltr">{{ project.code }}</span>
                            <template v-if="project.service"> · {{ project.service }}</template>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <AppBadge :tone="projectTone(project.status)" dot>{{ t(`projects.statuses.${project.status}`) }}</AppBadge>
                        <AppBadge v-if="project.late" tone="bad">{{ t('projects.portal_page.late') }}</AppBadge>
                    </div>
                </div>

                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-1 text-[12.5px] sm:grid-cols-3">
                    <div>
                        <dt class="text-faint">{{ t('projects.portal_page.starts') }}</dt>
                        <dd>{{ project.starts_on ? formatDate(project.starts_on) : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-faint">{{ t('projects.portal_page.due') }}</dt>
                        <dd>{{ project.due_on ? formatDate(project.due_on) : '—' }}</dd>
                    </div>
                    <div v-if="project.finished_on">
                        <dt class="text-faint">{{ t('projects.portal_page.finished') }}</dt>
                        <dd>{{ formatDate(project.finished_on) }}</dd>
                    </div>
                </dl>

                <div v-if="project.tasks_total" class="mt-4">
                    <div class="mb-1 flex justify-between text-[12.5px] text-muted">
                        <span>{{ t('projects.portal_page.progress', { done: formatNumber(project.tasks_done), total: formatNumber(project.tasks_total) }) }}</span>
                        <span class="tabular">{{ formatNumber(progress(counts(project))) }}%</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="progress(counts(project))" aria-valuemin="0" aria-valuemax="100">
                        <span class="block h-full rounded-full bg-brand" :style="{ width: `${progress(counts(project))}%` }" />
                    </div>
                </div>

                <!-- Milestones (PJ-3): dates and progress, never money. -->
                <div v-if="project.milestones?.length" class="mt-4">
                    <h3 class="mb-1.5 text-[12.5px] font-semibold text-fg-2">{{ t('projects.portal_page.milestones') }}</h3>
                    <ol class="space-y-1.5">
                        <li v-for="milestone in project.milestones" :key="milestone.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-subtle/70 px-3 py-2">
                            <Flag class="size-4 shrink-0" :class="milestone.status === 'done' ? 'text-ok' : 'text-faint'" aria-hidden="true" />
                            <span class="min-w-0 flex-1 text-[13.5px] font-medium" dir="auto">{{ milestone.title }}</span>
                            <span v-if="milestone.tasks_total" class="tabular text-[12px] text-muted">{{ t('projects.portal_page.progress', { done: formatNumber(milestone.tasks_done), total: formatNumber(milestone.tasks_total) }) }}</span>
                            <span v-if="milestone.due_on" class="text-[12px] text-muted">{{ formatDate(milestone.due_on) }}</span>
                            <AppBadge :tone="milestone.status === 'done' ? 'ok' : 'neutral'">{{ t(`projects.milestones.statuses.${milestone.status}`) }}</AppBadge>
                        </li>
                    </ol>
                </div>

                <!-- Files (PJ-5): only those the company shared; each link works for a few minutes. -->
                <div v-if="project.files?.length" class="mt-4">
                    <h3 class="mb-1.5 text-[12.5px] font-semibold text-fg-2">{{ t('projects.portal_page.files') }}</h3>
                    <ul class="space-y-1.5">
                        <li v-for="file in project.files" :key="file.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-subtle/70 px-3 py-2">
                            <Paperclip class="size-4 shrink-0 text-muted" aria-hidden="true" />
                            <a :href="appUrl(file.url)" target="_blank" rel="noopener" class="min-w-0 flex-1 truncate text-[13.5px] font-medium text-brand hover:underline" dir="auto">{{ file.title }}</a>
                            <span class="text-[12px] text-muted">{{ [file.type?.toUpperCase(), formatDate(file.created_at)].filter(Boolean).join(' · ') }}</span>
                        </li>
                    </ul>
                    <p class="mt-1 text-[12px] text-muted">{{ t('projects.portal_page.files_hint') }}</p>
                </div>

                <ul v-if="project.tasks?.length" class="mt-4 divide-y divide-line border-t border-line">
                    <li v-for="task in project.tasks" :key="task.id" class="flex items-center gap-3 py-2.5">
                        <CheckCircle2 v-if="task.status === 'done'" class="size-4 shrink-0 text-ok" aria-hidden="true" />
                        <Circle v-else class="size-4 shrink-0 text-faint" aria-hidden="true" />
                        <span class="min-w-0 flex-1 text-[13.5px]" :class="task.status === 'done' ? 'text-muted' : ''" dir="auto">{{ task.title }}</span>
                        <span v-if="task.due_on && task.status !== 'done'" class="text-[12px] text-muted">{{ formatDate(task.due_on) }}</span>
                        <AppBadge :tone="taskTone(task.status)">{{ t(`projects.task_statuses.${task.status}`) }}</AppBadge>
                    </li>
                </ul>
            </section>
        </template>
    </PageFrame>
</template>
