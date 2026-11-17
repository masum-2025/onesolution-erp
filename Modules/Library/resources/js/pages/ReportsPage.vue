<script setup>
import { computed, ref } from 'vue';
import { BarChart3 } from 'lucide-vue-next';
import { AppButton, AppField, DateInput, EmptyState, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { titleOf } from '../lib';

/**
 * The library at a glance: titles, members, copies by state, books out
 * and late, the most borrowed books in a period (the last 30 days unless
 * chosen) and fines by state.
 */
const api = libraryApi(currentOrganization().id);
const from = ref('');
const to = ref('');
const view = useResource(() => api.summary({ from: from.value || undefined, to: to.value || undefined }));
const report = computed(() => view.data.value?.data ?? null);
const stock = computed(() => Object.entries(report.value?.stock ?? {}));
const tiles = computed(() => (report.value ? [
    { key: 'titles', value: report.value.titles },
    { key: 'members', value: report.value.members },
    { key: 'open_loans', value: report.value.open_loans },
    { key: 'overdue', value: report.value.overdue, tone: report.value.overdue ? 'text-bad' : '' },
    { key: 'issued_in_period', value: report.value.issued_in_period },
] : []));

const exported = computed(() => ({
    module: 'library',
    page: 'library.reports',
    columns: [
        { key: 'title', label: t('library.fields.title'), value: (row) => titleOf(row.book?.title) },
        { key: 'authors', label: t('library.fields.authors'), value: (row) => row.book?.authors },
        { key: 'loans', label: t('library.reports.times'), type: 'number' },
    ],
    rows: report.value?.popular ?? [],
}));
</script>

<template>
    <PageFrame guide="library.guide.reports" :title="t('library.reports.title')" :description="report ? t('library.reports.period', { from: formatDate(report.from), to: formatDate(report.to) }) : t('library.reports.text')" width="xl" :resource="view" :export="exported">
        <form class="mb-4 flex flex-wrap items-end gap-3" @submit.prevent="view.reload()">
            <AppField v-slot="{ id }" :label="t('library.reports.from')">
                <DateInput :id="id" v-model="from" not-future />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.reports.to')">
                <DateInput :id="id" v-model="to" :min="from" not-future />
            </AppField>
            <AppButton type="submit" variant="primary">{{ t('library.reports.show') }}</AppButton>
        </form>

        <template v-if="report">
            <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div v-for="tile in tiles" :key="tile.key" class="card p-3.5">
                    <p class="text-[12.5px] text-muted">{{ t(`library.reports.${tile.key}`) }}</p>
                    <p class="mt-1 text-[22px] font-semibold tabular" :class="tile.tone || 'text-fg'">{{ formatNumber(tile.value) }}</p>
                </div>
            </div>

            <div class="grid gap-4 lg:grid-cols-3">
                <section class="card p-4 lg:col-span-2">
                    <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.reports.popular') }}</h2>
                    <EmptyState v-if="!report.popular.length" :icon="BarChart3" :title="t('library.reports.no_loans')" />
                    <ol v-else class="divide-y divide-line">
                        <li v-for="(row, index) in report.popular" :key="row.book?.id ?? index" class="flex items-center gap-3 py-2 text-[13px]">
                            <span class="w-6 text-end text-muted tabular">{{ formatNumber(index + 1) }}</span>
                            <span class="min-w-0 flex-1">
                                <RouterLink v-if="row.book" :to="{ name: 'library-book', params: { id: row.book.id } }" class="font-medium text-fg hover:text-brand">{{ titleOf(row.book.title) }}</RouterLink>
                                <span v-if="row.book?.authors" class="text-muted"> · {{ row.book.authors }}</span>
                            </span>
                            <span class="tabular text-fg-2">{{ t('library.reports.times_n', { n: formatNumber(row.loans) }) }}</span>
                        </li>
                    </ol>
                </section>

                <div class="space-y-4">
                    <section class="card p-4">
                        <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.reports.stock') }}</h2>
                        <p v-if="!stock.length" class="text-[13px] text-muted">{{ t('library.reports.no_copies') }}</p>
                        <dl v-else class="space-y-1.5 text-[13px]">
                            <div v-for="[status, count] in stock" :key="status" class="flex justify-between gap-2">
                                <dt class="text-fg-2">{{ t(`library.copy_status.${status}`) }}</dt>
                                <dd class="tabular font-medium">{{ formatNumber(count) }}</dd>
                            </div>
                        </dl>
                    </section>
                    <section class="card p-4">
                        <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.fines.title') }}</h2>
                        <p v-if="!report.fines.length" class="text-[13px] text-muted">{{ t('library.reports.no_fines') }}</p>
                        <dl v-else class="space-y-1.5 text-[13px]">
                            <div v-for="row in report.fines" :key="`${row.status}-${row.currency}`" class="flex justify-between gap-2">
                                <dt class="text-fg-2">{{ t(`library.fine_status.${row.status}`) }} ({{ formatNumber(row.count) }})</dt>
                                <dd class="tabular font-medium">{{ formatMoney({ amount: row.amount_minor, currency: row.currency }) }}</dd>
                            </div>
                        </dl>
                    </section>
                </div>
            </div>
        </template>
    </PageFrame>
</template>
