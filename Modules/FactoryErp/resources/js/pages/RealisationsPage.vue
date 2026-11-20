<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { Banknote, CalendarClock } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * Export money: what the banks still owe on accepted document sets, by due
 * date (soon in amber, past in red), and what they paid, part by part,
 * with short, charges, BTB paid, retention and net. Money is recorded on
 * the document set itself.
 */
const api = factoryApi(currentOrganization().id);
const route = useRoute();
const tab = ref(route.query.tab === 'received' ? 'received' : 'due');
const tabs = computed(() => ['due', 'received'].map((value) => ({ value, label: t(`factory_erp.realisations.tabs.${value}`) })));
const view = useResource(() => (tab.value === 'due' ? api.exportDues() : api.realisations()));
const rows = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const money = (minor, currency) => formatMoney({ amount: minor, currency });
function addDays(date, days) {
    const value = new Date(`${date}T00:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);
    return value.toISOString().slice(0, 10);
}
function dueTone(due) {
    const today = meta.value.today ?? '';
    if (!due.due_on) return 'neutral';
    return due.due_on < today ? 'bad' : due.due_on <= addDays(today, meta.value.warn_days ?? 7) ? 'warn' : 'neutral';
}
const totals = computed(() => {
    const sums = {};
    for (const row of rows.value) sums[row.currency] = (sums[row.currency] ?? 0) + (tab.value === 'due' ? row.outstanding_minor : row.amount_minor);
    return Object.entries(sums).map(([currency, minor]) => money(minor, currency)).join(' · ');
});

const exported = computed(() => (tab.value === 'due' ? {
    module: 'factory_erp',
    page: 'factory_erp.export_dues',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'lc', label: t('factory_erp.btb.master'), value: (row) => meta.value.lcs?.[row.lc_id] ?? '' },
        { key: 'bank_ref', label: t('factory_erp.export_docs.bank_ref') },
        { key: 'due_on', label: t('factory_erp.export_docs.due_on'), type: 'date' },
        { key: 'value_minor', label: t('factory_erp.export.value'), type: 'money' },
        { key: 'outstanding_minor', label: t('factory_erp.realisations.outstanding'), type: 'money' },
    ],
    rows: rows.value,
} : {
    module: 'factory_erp',
    page: 'factory_erp.realisations',
    columns: [
        { key: 'received_on', label: t('factory_erp.realisations.received_on'), type: 'date' },
        { key: 'set', label: t('factory_erp.realisations.set'), value: (row) => meta.value.sets?.[row.export_doc_id] ?? '' },
        { key: 'amount_minor', label: t('factory_erp.realisations.amount'), type: 'money' },
        { key: 'short_minor', label: t('factory_erp.realisations.short'), type: 'money' },
        { key: 'bank_charges_minor', label: t('factory_erp.realisations.charges'), type: 'money' },
        { key: 'btb_minor', label: t('factory_erp.realisations.btbs'), type: 'money' },
        { key: 'erq_minor', label: t('factory_erp.realisations.erq_short'), type: 'money' },
        { key: 'net_minor', label: t('factory_erp.realisations.net'), type: 'money' },
        { key: 'bank_ref', label: t('factory_erp.export_docs.bank_ref') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.realisations" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.realisations.title')" :description="t('factory_erp.realisations.text')" width="full" :export="exported">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 print:hidden">
            <AppSegmented v-model="tab" :options="tabs" @update:model-value="view.reload()" />
            <p v-if="rows.length" class="text-[13px] text-muted">{{ t(`factory_erp.realisations.total_${tab}`, { value: totals }) }}</p>
        </div>
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="5" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <section v-else-if="!rows.length" class="card">
            <EmptyState :icon="tab === 'due' ? CalendarClock : Banknote" :title="t(`factory_erp.realisations.empty_${tab}`)" :text="t(`factory_erp.realisations.empty_${tab}_text`)" />
        </section>
        <ul v-else-if="tab === 'due'" class="card divide-y divide-line">
            <li v-for="due in rows" :key="due.id">
                <RouterLink :to="{ name: 'fac-export-doc', params: { id: due.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3 hover:bg-subtle/60">
                    <div class="min-w-0 flex-1">
                        <p class="font-mono text-[14px] font-semibold text-fg" dir="ltr">{{ due.number }}</p>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.btb.against', { number: meta.lcs?.[due.lc_id] ?? '' }) }}<template v-if="due.bank_ref"> · <span dir="ltr">{{ due.bank_ref }}</span></template></p>
                    </div>
                    <div class="text-end">
                        <p class="tabular font-semibold">{{ money(due.outstanding_minor, due.currency) }}</p>
                        <p v-if="due.outstanding_minor !== due.value_minor" class="text-[12px] text-muted">{{ t('factory_erp.realisations.of_value', { value: money(due.value_minor, due.currency) }) }}</p>
                    </div>
                    <AppBadge :tone="dueTone(due)" dot>{{ due.due_on ? t('factory_erp.export_docs.due', { date: day(due.due_on) }) : t('factory_erp.export_docs.statuses.accepted') }}</AppBadge>
                </RouterLink>
            </li>
        </ul>
        <ul v-else class="card divide-y divide-line">
            <li v-for="row in rows" :key="row.id">
                <RouterLink :to="{ name: 'fac-export-doc', params: { id: row.export_doc_id } }" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3 hover:bg-subtle/60" :class="row.reverses_id || row.reversed ? 'opacity-70' : ''">
                    <div class="min-w-0 flex-1">
                        <p class="text-[14px] font-semibold text-fg"><span class="font-mono" dir="ltr">{{ meta.sets?.[row.export_doc_id] ?? '' }}</span> · {{ day(row.received_on) }}</p>
                        <p class="text-[12.5px] text-muted">
                            {{ t('factory_erp.realisations.breakdown', { charges: money(row.bank_charges_minor, row.currency), btb: money(row.btb_minor, row.currency), erq: money(row.erq_minor, row.currency), net: money(row.net_minor, row.currency) }) }}
                            <template v-if="row.short_minor"> · {{ t('factory_erp.realisations.short_line', { short: money(row.short_minor, row.currency), reason: row.short_reason ?? '' }) }}</template>
                        </p>
                    </div>
                    <AppBadge v-if="row.reverses_id" tone="neutral">{{ t('factory_erp.realisations.reversal') }}</AppBadge>
                    <AppBadge v-else-if="row.reversed" tone="neutral">{{ t('factory_erp.realisations.taken_back') }}</AppBadge>
                    <span class="tabular font-semibold">{{ money(row.amount_minor, row.currency) }}</span>
                </RouterLink>
            </li>
        </ul>
    </PageFrame>
</template>
