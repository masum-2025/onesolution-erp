<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { BarChart3, ChevronRight, Clock } from 'lucide-vue-next';
import { EmptyState, PageFrame } from '@/ui';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { readPref, writePref } from '@/lib/storage';
import { t } from '@/lib/i18n';
import { matchReports, rememberReport } from '@/lib/reports';

/**
 * Every report the person may open here, from each module that is on
 * (Accounting, Education, Exams, Fees, Attendance, Library, Awards…),
 * grouped by module, with a search and the last few opened on top (kept in
 * this browser only). Each report's own page checks access again.
 */
const router = useRouter();
const view = useResource(() => api('/api/reports'));
const modules = computed(() => view.data.value?.data ?? []);
const search = ref('');
const shown = computed(() => matchReports(modules.value, search.value));

const RECENT = 'reports.recent';
const recentKeys = ref(String(readPref(RECENT, '') || '').split(',').filter(Boolean));
const recent = computed(() => recentKeys.value
    .map((key) => modules.value.flatMap((module) => module.reports.map((report) => ({ ...report, module: module.module, moduleName: module.name }))).find((report) => `${report.module}.${report.key}` === key))
    .filter(Boolean));

function open(module, report) {
    recentKeys.value = rememberReport(recentKeys.value, `${module}.${report.key}`);
    writePref(RECENT, recentKeys.value.join(','));
    router.push(report.route);
}
</script>

<template>
    <PageFrame guide="reports.guide.hub" :title="t('reports.title')" :description="t('reports.text')" width="lg" :resource="view" :empty="{ when: !modules.length, icon: BarChart3, title: t('reports.empty_title'), text: t('reports.empty_text') }">
        <input v-model="search" type="search" class="field-input mb-4 max-w-sm" :placeholder="t('reports.search')" :aria-label="t('reports.search')" />

        <section v-if="recent.length && !search.trim()" class="mb-5">
            <h2 class="mb-2 flex items-center gap-1.5 text-[13px] font-semibold text-muted"><Clock class="size-4" /> {{ t('reports.recent') }}</h2>
            <div class="flex flex-wrap gap-2">
                <button v-for="report in recent" :key="`${report.module}.${report.key}`" type="button" class="rounded-full border border-line bg-surface px-3 py-1.5 text-[13px] hover:border-brand" @click="open(report.module, report)">
                    {{ report.label }} <span class="text-muted">· {{ report.moduleName }}</span>
                </button>
            </div>
        </section>

        <div v-if="!shown.length" class="card">
            <EmptyState :icon="BarChart3" :title="t('reports.no_match_title')" :text="t('reports.no_match_text')" />
        </div>
        <div v-else class="grid gap-4 md:grid-cols-2">
            <section v-for="module in shown" :key="module.module" class="card p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ module.name }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="report in module.reports" :key="report.key">
                        <button type="button" class="flex w-full items-center justify-between gap-3 py-2.5 text-start hover:text-brand" @click="open(module.module, report)">
                            <span>
                                <span class="block font-medium">{{ report.label }}</span>
                                <span v-if="report.description" class="block text-[12.5px] text-muted">{{ report.description }}</span>
                            </span>
                            <ChevronRight class="size-4 shrink-0 text-muted rtl:rotate-180" />
                        </button>
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
