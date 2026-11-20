<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { BarChart3 } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { readPref, writePref } from '@/lib/storage';
import { formatDate, formatDecimal, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { dhuText } from '../lib';

/**
 * Quality reports for a period (the last 30 days unless picked):
 * - Defect Pareto: kinds of defect, most first, with each one's share and
 *   the running share, on the floor (by line) or on incoming material.
 * - Suppliers: incoming lots checked, passed, failed and rejected, the
 *   weakest supplier first.
 * - DHU trend: end-line DHU per line, day by day.
 * Bars carry their numbers as text, so they read without colour.
 */
const api = factoryApi(currentOrganization().id);
const report = ref(readPref('factory.qc.report', 'pareto'));
watch(report, (value) => writePref('factory.qc.report', value));
const tabs = computed(() => ['pareto', 'suppliers', 'dhu'].map((key) => ({ key, label: t(`factory_erp.qc_reports.tabs.${key}`) })));
const filters = reactive({ from: '', to: '', place: 'floor', line_id: '' });
const query = computed(() => Object.fromEntries(Object.entries({
    from: filters.from, to: filters.to, ...(report.value === 'pareto' ? { place: filters.place } : {}),
    ...(report.value !== 'suppliers' && !(report.value === 'pareto' && filters.place === 'incoming') ? { line_id: filters.line_id } : {}),
}).filter(([, value]) => value)));
const result = useResource(() => api.qcReport(report.value, query.value));
watch([report, query], () => result.reload(), { deep: true });
const data = computed(() => result.data.value?.data ?? null);
const meta = computed(() => result.data.value?.meta ?? null);
const percent = (bp) => formatDecimal((bp / 100).toFixed(1));
const day = (date) => formatDate(`${date}T00:00:00Z`, { day: 'numeric', month: 'short', timeZone: 'UTC' });
const empty = computed(() => (report.value === 'pareto' ? !data.value?.rows?.length : !data.value?.length));
const maxDhu = computed(() => Math.max(1, ...(report.value === 'dhu' && Array.isArray(data.value) ? data.value.flatMap((line) => line.days.map((one) => one.dhu_bp ?? 0)) : [1])));

const exported = computed(() => {
    if (!data.value || empty.value) return null;
    const base = { module: 'factory_erp', page: `factory_erp.qc_reports.${report.value}` };
    if (report.value === 'pareto') {
        return { ...base, rows: data.value.rows, columns: [
            { key: 'code', label: t('factory_erp.defects.code') },
            { key: 'name', label: t('factory_erp.defects.name') },
            { key: 'severity', label: t('factory_erp.defects.severity_label'), value: (row) => (row.severity ? t(`factory_erp.defects.severity.${row.severity}`) : '') },
            { key: 'count', label: t('factory_erp.qc.defects'), type: 'number' },
            { key: 'share', label: t('factory_erp.qc_reports.share'), type: 'number', value: (row) => row.share_bp / 100 },
            { key: 'cumulative', label: t('factory_erp.qc_reports.cumulative'), type: 'number', value: (row) => row.cumulative_bp / 100 },
        ] };
    }
    if (report.value === 'suppliers') {
        return { ...base, rows: data.value, columns: [
            { key: 'name', label: t('factory_erp.incoming.supplier'), value: (row) => row.name ?? t('factory_erp.incoming.no_supplier') },
            { key: 'lots', label: t('factory_erp.qc_reports.lots'), type: 'number' },
            { key: 'passed', label: t('factory_erp.qc_reports.passed'), type: 'number' },
            { key: 'failed', label: t('factory_erp.qc_reports.failed'), type: 'number' },
            { key: 'rejected', label: t('factory_erp.qc_reports.rejected'), type: 'number' },
            { key: 'pass_rate', label: t('factory_erp.qc_reports.pass_rate'), type: 'number', value: (row) => row.pass_rate_bp / 100 },
        ] };
    }
    return { ...base, rows: data.value.flatMap((line) => line.days.map((one) => ({ ...one, code: line.code }))), columns: [
        { key: 'code', label: t('factory_erp.export.line') },
        { key: 'date', label: t('factory_erp.qc_reports.day'), type: 'date' },
        { key: 'checked', label: t('factory_erp.export.checked'), type: 'number' },
        { key: 'defects', label: t('factory_erp.qc.defects'), type: 'number' },
        { key: 'dhu', label: t('factory_erp.export.dhu'), type: 'number', value: (row) => (row.dhu_bp === null ? null : Number(dhuText(row.dhu_bp))) },
    ] };
});
</script>

<template>
    <PageFrame guide="factory_erp.guide.qc_reports" :title="t('factory_erp.qc_reports.title')" :description="t('factory_erp.qc_reports.text')" width="lg" :export="exported">
        <AppTabs v-model="report" :tabs="tabs" :label="t('factory_erp.qc_reports.title')" class="mb-4" />
        <section class="card mb-5 grid grid-cols-2 gap-3 p-4 sm:grid-cols-4">
            <AppField v-slot="{ id }" :label="t('factory_erp.qc_reports.from')"><DateInput :id="id" v-model="filters.from" not-future /></AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.qc_reports.to')"><DateInput :id="id" v-model="filters.to" not-future /></AppField>
            <AppField v-if="report === 'pareto'" v-slot="{ id }" :label="t('factory_erp.qc_reports.place')">
                <select :id="id" v-model="filters.place" class="field-input">
                    <option value="floor">{{ t('factory_erp.qc_reports.places.floor') }}</option>
                    <option value="incoming">{{ t('factory_erp.qc_reports.places.incoming') }}</option>
                </select>
            </AppField>
            <AppField v-if="report !== 'suppliers' && !(report === 'pareto' && filters.place === 'incoming')" v-slot="{ id }" :label="t('factory_erp.output.line')">
                <select :id="id" v-model="filters.line_id" class="field-input">
                    <option value="">{{ t('factory_erp.qc_reports.all_lines') }}</option>
                    <option v-for="line in meta?.lines ?? []" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                </select>
            </AppField>
            <p v-if="meta" class="col-span-2 self-end text-[12.5px] text-muted sm:col-span-4">{{ t('factory_erp.qc_reports.period', { from: day(meta.from), to: day(meta.to) }) }}</p>
        </section>

        <SkeletonRows v-if="result.loading.value && !data" :rows="6" />
        <ErrorState v-else-if="result.error.value" :error="result.error.value" @retry="result.reload()" />
        <section v-else-if="empty" class="card"><EmptyState :icon="BarChart3" :title="t('factory_erp.qc_reports.empty_title')" :text="t('factory_erp.qc_reports.empty_text')" /></section>

        <section v-else-if="report === 'pareto'" class="card p-4">
            <p class="mb-3 text-[13px] text-muted">{{ t('factory_erp.qc_reports.total', { count: formatNumber(data.total) }) }}</p>
            <ul class="grid gap-2">
                <li v-for="row in data.rows" :key="row.defect_type_id" class="grid grid-cols-[minmax(0,10rem)_1fr_auto] items-center gap-3 text-[13px]">
                    <span class="truncate font-medium text-fg">{{ row.name ?? row.code }}</span>
                    <span class="h-6 rounded-md bg-subtle">
                        <span class="block h-6 rounded-md bg-bad/70" :style="{ inlineSize: `${Math.max(2, row.share_bp / 100)}%` }" />
                    </span>
                    <span class="tabular text-end text-muted">{{ formatNumber(row.count) }} · {{ percent(row.share_bp) }}% · Σ {{ percent(row.cumulative_bp) }}%</span>
                </li>
            </ul>
            <p class="mt-3 text-[12px] text-muted">{{ t('factory_erp.qc_reports.pareto_hint') }}</p>
        </section>

        <section v-else-if="report === 'suppliers'" class="card overflow-x-auto">
            <table class="w-full text-[13px]">
                <thead><tr class="text-[12px] text-muted">
                    <th class="px-4 py-2 text-start font-medium">{{ t('factory_erp.incoming.supplier') }}</th>
                    <th class="px-2 py-2 text-end font-medium">{{ t('factory_erp.qc_reports.lots') }}</th>
                    <th class="px-2 py-2 text-end font-medium">{{ t('factory_erp.qc_reports.passed') }}</th>
                    <th class="px-2 py-2 text-end font-medium">{{ t('factory_erp.qc_reports.failed') }}</th>
                    <th class="px-2 py-2 text-end font-medium">{{ t('factory_erp.qc_reports.rejected') }}</th>
                    <th class="px-4 py-2 text-start font-medium">{{ t('factory_erp.qc_reports.pass_rate') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="row in data" :key="row.supplier_party_id ?? 'none'">
                        <td class="px-4 py-2 font-medium text-fg">{{ row.name ?? t('factory_erp.incoming.no_supplier') }}</td>
                        <td class="tabular px-2 py-2 text-end">{{ formatNumber(row.lots) }}</td>
                        <td class="tabular px-2 py-2 text-end">{{ formatNumber(row.passed) }}</td>
                        <td class="tabular px-2 py-2 text-end" :class="row.failed ? 'text-bad' : ''">{{ formatNumber(row.failed) }}</td>
                        <td class="tabular px-2 py-2 text-end">{{ formatNumber(row.rejected) }}</td>
                        <td class="px-4 py-2">
                            <span class="flex items-center gap-2">
                                <span class="h-2 w-24 rounded bg-bad-soft"><span class="block h-2 rounded bg-ok" :style="{ inlineSize: `${row.pass_rate_bp / 100}%` }" /></span>
                                <span class="tabular">{{ percent(row.pass_rate_bp) }}%</span>
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section v-else class="grid gap-4">
            <article v-for="line in data" :key="line.line_id" class="card p-4">
                <header class="mb-3 flex flex-wrap items-baseline gap-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ line.code }} · {{ line.name }}</h2>
                    <span class="tabular text-[12.5px] text-muted">{{ t('factory_erp.qc.endline_line', { checked: formatNumber(line.checked), defects: formatNumber(line.defects), dhu: formatDecimal(dhuText(line.dhu_bp ?? 0)) }) }}</span>
                </header>
                <div class="flex items-end gap-1 overflow-x-auto pb-1" role="list">
                    <div v-for="one in line.days" :key="one.date" class="flex w-12 shrink-0 flex-col items-center gap-1" role="listitem" :aria-label="`${day(one.date)}: DHU ${dhuText(one.dhu_bp ?? 0)}`">
                        <span class="tabular text-[11px] text-fg">{{ formatDecimal(dhuText(one.dhu_bp ?? 0)) }}</span>
                        <span class="w-8 rounded-t bg-warn/70" :style="{ blockSize: `${Math.max(3, Math.round(((one.dhu_bp ?? 0) / maxDhu) * 80))}px` }" />
                        <span class="text-[10.5px] text-muted">{{ day(one.date) }}</span>
                    </div>
                </div>
            </article>
        </section>
    </PageFrame>
</template>
