<script setup>
import { computed, reactive, watch } from 'vue';
import { HeartHandshake } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { formatNumber } from '@/lib/format';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';

/**
 * The donor report: for each donor, what was given, spent on bills and on
 * stipends in the days chosen, what the fund holds today, and how many
 * students it helped. Printed or exported for the managing committee or the donors.
 */
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const period = reactive({ from: '', to: '' });
const report = useResource(() => api.scholarshipReport({ from: period.from || undefined, to: period.to || undefined }));
watch(() => [period.from, period.to], () => {
    if (!period.from || !period.to || period.from <= period.to) report.reload();
});
const rows = computed(() => report.data.value?.data ?? []);
const totals = computed(() => report.data.value?.totals ?? null);
const discounts = computed(() => report.data.value?.discounts ?? []);
const badPeriod = computed(() => period.from && period.to && period.from > period.to);

const exported = computed(() => ({
    module: 'education_fees',
    page: 'education_fees.scholarship_report',
    columns: [
        { key: 'name', label: t('education_fees.donors.name'), value: (row) => row.donor.name },
        { key: 'given_minor', label: t('education_fees.donors.given'), type: 'money', currency: setup.currency.value },
        { key: 'bills_minor', label: t('education_fees.report.bills'), type: 'money', currency: setup.currency.value },
        { key: 'stipends_minor', label: t('education_fees.report.stipends'), type: 'money', currency: setup.currency.value },
        { key: 'balance_minor', label: t('education_fees.donors.balance'), type: 'money', currency: setup.currency.value },
        { key: 'schemes', label: t('education_fees.donors.schemes') },
        { key: 'students', label: t('education_fees.scholarships.students') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="education_fees.guide.scholarship_report" :guide-settings="{ name: 'module-settings', params: { module: 'education_fees' } }" :title="t('education_fees.report.title')" :description="t('education_fees.report.text')" width="xl" :export="exported">
        <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
            <AppField v-slot="{ id }" :label="t('education_fees.report.from')"><DateInput :id="id" v-model="period.from" /></AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.report.to')" :error="badPeriod ? t('education_fees.report.bad_period') : null"><DateInput :id="id" v-model="period.to" :min="period.from" /></AppField>
            <p class="pb-2 text-[12.5px] text-muted">{{ t('education_fees.report.balance_note') }}</p>
        </div>
        <p class="mb-3 hidden text-[13px] print:block">{{ period.from || period.to ? `${period.from || '…'} – ${period.to || '…'}` : t('education_fees.report.all_time') }}</p>
        <section class="card">
            <SkeletonRows v-if="report.loading.value && !report.data.value" :rows="5" />
            <ErrorState v-else-if="report.error.value" compact :error="report.error.value" @retry="report.reload()" />
            <EmptyState v-else-if="!rows.length && !discounts.length" :icon="HeartHandshake" :title="t('education_fees.donors.empty')" :text="t('education_fees.report.empty_text')" compact />
            <p v-else-if="!rows.length" class="px-5 py-5 text-[13px] text-muted">{{ t('education_fees.report.empty_text') }}</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="bg-subtle text-[12px] text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ t('education_fees.donors.name') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.donors.given') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.report.bills') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.report.stipends') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.donors.balance') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.scholarships.students') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="row in rows" :key="row.donor.id">
                            <td class="px-4 py-2"><RouterLink class="font-medium text-fg hover:underline" :to="{ name: 'fees-donor', params: { id: row.donor.id } }">{{ row.donor.name }}</RouterLink></td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(row.given_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(row.bills_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(row.stipends_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end font-semibold">{{ setup.money(row.balance_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ formatNumber(row.students) }}</td>
                        </tr>
                    </tbody>
                    <tfoot v-if="totals" class="border-t-2 border-line font-semibold">
                        <tr>
                            <td class="px-4 py-2">{{ t('education_fees.report.total') }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(totals.given_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(totals.bills_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(totals.stipends_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(totals.balance_minor) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ formatNumber(totals.students) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <!-- Discount scholarships: the institution bears them, so they show what came off the bills. -->
        <section v-if="discounts.length" class="card mt-5">
            <header class="border-b border-line px-5 py-3">
                <h2 class="text-[13.5px] font-semibold text-fg">{{ t('education_fees.report.discounts') }}</h2>
                <p class="text-[12px] text-muted">{{ t('education_fees.report.discounts_text') }}</p>
            </header>
            <div class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="bg-subtle text-[12px] text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ t('education_fees.scholarships.name') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.scholarships.students') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.report.discount_given') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="row in discounts" :key="row.scholarship.id">
                            <td class="px-4 py-2"><RouterLink class="font-medium text-fg hover:underline" :to="{ name: 'fees-scholarship', params: { id: row.scholarship.id } }">{{ row.scholarship.name }}</RouterLink></td>
                            <td class="tabular px-4 py-2 text-end">{{ formatNumber(row.students) }}</td>
                            <td class="tabular px-4 py-2 text-end font-semibold">{{ setup.money(row.discount_minor) }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="border-t-2 border-line font-semibold">
                        <tr>
                            <td class="px-4 py-2">{{ t('education_fees.report.total') }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ formatNumber(discounts.reduce((sum, row) => sum + row.students, 0)) }}</td>
                            <td class="tabular px-4 py-2 text-end">{{ setup.money(discounts.reduce((sum, row) => sum + row.discount_minor, 0)) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </PageFrame>
</template>
