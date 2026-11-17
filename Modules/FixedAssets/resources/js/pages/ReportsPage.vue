<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { BarChart3 } from 'lucide-vue-next';
import { EmptyState, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { nameOf } from '../lib';

/**
 * The assets at a glance: how many, what they cost and are worth now, by
 * category; how many are with people, late back, waiting to be sold or
 * written off, and whose warranty ends within 30 days. Tiles open the list.
 */
const api = assetsApi(currentOrganization().id);
const router = useRouter();
const view = useResource(() => api.summary());
const report = computed(() => view.data.value?.data ?? null);
const money = (amount) => formatMoney({ amount, currency: report.value?.currency });
const tiles = computed(() => (report.value ? [
    { key: 'assets', value: formatNumber(report.value.totals.assets), to: { name: 'fixed-assets' } },
    { key: 'book_value', value: money(report.value.totals.book_value_minor) },
    { key: 'handed_over', value: formatNumber(report.value.handed_over), to: { name: 'fixed-assets-handovers' } },
    { key: 'late_returns', value: formatNumber(report.value.late_returns), tone: report.value.late_returns ? 'text-bad' : '', to: { name: 'fixed-assets-handovers', query: { late: '1' } } },
    { key: 'pending_disposals', value: formatNumber(report.value.pending_disposals), tone: report.value.pending_disposals ? 'text-warn' : '', to: { name: 'fixed-assets-disposals' } },
    { key: 'warranty_ending', value: formatNumber(report.value.warranty_ending) },
] : []));

const exported = computed(() => ({
    module: 'fixed_assets',
    page: 'fixed_assets.reports',
    columns: [
        { key: 'category', label: t('fixed_assets.fields.category'), value: (row) => nameOf(row.category?.name) },
        { key: 'assets', label: t('fixed_assets.reports.count'), type: 'number' },
        { key: 'cost_minor', label: t('fixed_assets.fields.cost'), type: 'money', currency: report.value?.currency },
        { key: 'accumulated_minor', label: t('fixed_assets.fields.accumulated'), type: 'money', currency: report.value?.currency },
        { key: 'book_value_minor', label: t('fixed_assets.fields.book_value'), type: 'money', currency: report.value?.currency },
    ],
    rows: report.value?.by_category ?? [],
}));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.reports" :title="t('fixed_assets.reports.title')" :description="t('fixed_assets.reports.text')" width="lg" :resource="view" :export="exported">
        <template v-if="report">
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <component :is="tile.to ? 'button' : 'div'" v-for="tile in tiles" :key="tile.key" type="button" class="card p-4 text-start" :class="tile.to ? 'transition hover:border-brand' : ''" @click="tile.to && router.push(tile.to)">
                    <p class="text-[12.5px] text-muted">{{ t(`fixed_assets.reports.${tile.key}`) }}</p>
                    <p class="mt-1 text-[20px] font-semibold tabular" :class="tile.tone">{{ tile.value }}</p>
                </component>
            </div>

            <section class="card mt-4 overflow-x-auto p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('fixed_assets.reports.by_category') }}</h2>
                <EmptyState v-if="!report.by_category.length" :icon="BarChart3" :title="t('fixed_assets.reports.empty_title')" :text="t('fixed_assets.reports.empty_text')" />
                <table v-else class="w-full text-[13.5px]">
                    <thead class="text-[12px] text-muted">
                        <tr>
                            <th class="py-1.5 text-start font-medium">{{ t('fixed_assets.fields.category') }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.reports.count') }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.fields.cost') }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.fields.accumulated') }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.fields.book_value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in report.by_category" :key="row.category.id" class="border-t border-line">
                            <td class="py-1.5">{{ nameOf(row.category.name) }}</td>
                            <td class="py-1.5 text-end tabular">{{ formatNumber(row.assets) }}</td>
                            <td class="py-1.5 text-end tabular">{{ money(row.cost_minor) }}</td>
                            <td class="py-1.5 text-end tabular">{{ money(row.accumulated_minor) }}</td>
                            <td class="py-1.5 text-end tabular">{{ money(row.book_value_minor) }}</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line font-semibold">
                            <td class="py-2">{{ t('fixed_assets.reports.total') }}</td>
                            <td class="py-2 text-end tabular">{{ formatNumber(report.totals.assets) }}</td>
                            <td class="py-2 text-end tabular">{{ money(report.totals.cost_minor) }}</td>
                            <td class="py-2 text-end tabular">{{ money(report.totals.accumulated_minor) }}</td>
                            <td class="py-2 text-end tabular">{{ money(report.totals.book_value_minor) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </section>
        </template>
    </PageFrame>
</template>
