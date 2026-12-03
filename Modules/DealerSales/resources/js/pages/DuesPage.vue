<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CalendarClock, HeartPulse, Lock, TriangleAlert } from 'lucide-vue-next';
import { AppBadge, AppTabs, DateInput, PageFrame, localToday } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import { bucketLabel, money } from '../lib';

/**
 * What dealers owe, for the dealers the person looks after: ageing on a day
 * (the company's late buckets, from the books), days of sales owed per
 * territory over a window, and the early-warning list of health scores
 * (lowest first, warned and held marked). A row opens the dealer's account.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const TABS = ['ageing', 'dso', 'health'];
const tab = ref(TABS.includes(route.query.tab) ? route.query.tab : 'ageing');
const tabs = computed(() => TABS.map((key) => ({ key, label: t(`dealer_sales.dues.${key}_tab`) })));
const asOf = ref(route.query.as_of ?? localToday());
const days = ref(Number(route.query.days) || 90);
const WINDOWS = [30, 60, 90, 180, 365];

const resource = useResource(() => {
    if (tab.value === 'dso') return ds.dso({ days: days.value });
    if (tab.value === 'health') return ds.healthList();
    return ds.ageing({ as_of: asOf.value });
}, { keepData: false });
watch([tab, asOf, days], () => {
    if (tab.value === 'ageing' && !asOf.value) return;
    router.replace({ query: { ...(tab.value === 'ageing' ? {} : { tab: tab.value }), ...(tab.value === 'ageing' && asOf.value !== localToday() ? { as_of: asOf.value } : {}), ...(tab.value === 'dso' && days.value !== 90 ? { days: days.value } : {}) } });
    resource.reload();
});
const data = computed(() => resource.data.value?.data ?? null);
const ageing = computed(() => (tab.value === 'ageing' ? data.value : null));
const dso = computed(() => (tab.value === 'dso' ? data.value : null));
const health = computed(() => (tab.value === 'health' && Array.isArray(data.value) ? data.value : null));
const rows = computed(() => ageing.value?.rows ?? dso.value?.rows ?? health.value ?? []);
const noBooks = computed(() => tab.value === 'ageing' && ageing.value && !ageing.value.buckets.length);

function openDealer(id) {
    router.push({ name: 'dealer-sales-dealer', params: { id }, query: { tab: tab.value === 'health' ? 'health' : 'ledger' } });
}

const exported = computed(() => {
    if (ageing.value?.buckets.length) {
        const currency = ageing.value.currency;
        return {
            module: 'dealer_sales', page: 'dealer_sales.ageing',
            columns: [
                { key: 'number', label: t('dealer_sales.fields.number') },
                { key: 'name', label: t('dealer_sales.fields.dealer') },
                ...ageing.value.buckets.map((key) => ({ key, label: bucketLabel(key, t), value: (row) => money(row.buckets[key], currency) })),
                { key: 'net_minor', label: t('dealer_sales.ageing.net'), value: (row) => money(row.net_minor, currency) },
            ],
            rows: rows.value,
        };
    }
    if (dso.value) {
        return {
            module: 'dealer_sales', page: 'dealer_sales.dso',
            columns: [
                { key: 'territory', label: t('dealer_sales.fields.territory') },
                { key: 'owed_minor', label: t('dealer_sales.fields.owed'), value: (row) => money(row.owed_minor, currency.value) },
                { key: 'delivered_minor', label: t('dealer_sales.dso.delivered', { days: dso.value.days }), value: (row) => money(row.delivered_minor, currency.value) },
                { key: 'dso_days', label: t('dealer_sales.dso.days_owed'), value: (row) => (row.dso_days ?? '—') },
            ],
            rows: rows.value,
        };
    }
    if (health.value) {
        return {
            module: 'dealer_sales', page: 'dealer_sales.health',
            columns: [
                { key: 'number', label: t('dealer_sales.fields.number') },
                { key: 'name', label: t('dealer_sales.fields.dealer') },
                { key: 'score', label: t('dealer_sales.health.score') },
                { key: 'scored_on', label: t('dealer_sales.health.scored_on'), value: (row) => formatDate(row.scored_on) },
                { key: 'held', label: t('dealer_sales.fields.status'), value: (row) => t(row.held ? 'dealer_sales.health.held' : row.warned ? 'dealer_sales.health.warned' : 'dealer_sales.health.fine') },
            ],
            rows: rows.value,
        };
    }
    return null;
});
// DSO rows carry no currency; the company's currency comes with the lookups.
const lookups = useResource(() => ds.lookups());
const currency = computed(() => lookups.data.value?.data?.currency ?? null);
</script>

<template>
    <PageFrame guide="dealer_sales.guide.dues" :title="t('dealer_sales.dues.title')" :description="t('dealer_sales.dues.text')" width="xl" :export="exported" :resource="resource"
               :empty="{ when: !!data && !rows.length && !noBooks, icon: tab === 'health' ? HeartPulse : CalendarClock, title: t(`dealer_sales.dues.${tab}_empty`), text: t(`dealer_sales.dues.${tab}_empty_text`) }">
        <template #top>
            <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
                <AppTabs v-model="tab" :tabs="tabs" :label="t('dealer_sales.dues.title')" class="flex-1" />
                <label v-if="tab === 'ageing'" class="text-[13px]">
                    <span class="mb-1 block text-muted">{{ t('dealer_sales.ageing.as_of') }}</span>
                    <DateInput v-model="asOf" not-future />
                </label>
                <select v-if="tab === 'dso'" v-model.number="days" class="field-input w-auto" :aria-label="t('dealer_sales.dso.window')">
                    <option v-for="value in WINDOWS" :key="value" :value="value">{{ t('dealer_sales.dso.last_days', { days: value }) }}</option>
                </select>
            </div>
        </template>

        <p v-if="noBooks" class="card px-5 py-6 text-center text-[13.5px] text-muted">{{ t('dealer_sales.ageing.no_books') }}</p>

        <section v-else-if="ageing && rows.length" class="card overflow-x-auto">
            <table class="w-full text-[13.5px]">
                <thead class="border-b border-line text-[12.5px] text-muted">
                    <tr>
                        <th class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.dealer') }}</th>
                        <th v-for="key in ageing.buckets" :key="key" class="px-3 py-2 text-end font-medium">{{ bucketLabel(key, t) }}</th>
                        <th class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.ageing.net') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="row in rows" :key="row.dealer_id" class="cursor-pointer hover:bg-surface-2" tabindex="0" @click="openDealer(row.dealer_id)" @keydown.enter="openDealer(row.dealer_id)">
                        <td class="px-4 py-2"><span class="font-medium">{{ row.name }}</span> <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></td>
                        <td v-for="(key, index) in ageing.buckets" :key="key" class="px-3 py-2 text-end tabular-nums" :class="index > 0 && row.buckets[key] > 0 ? (index === ageing.buckets.length - 1 ? 'font-semibold text-bad' : 'text-warn') : ''">{{ row.buckets[key] ? money(row.buckets[key], ageing.currency) : '—' }}</td>
                        <td class="px-4 py-2 text-end font-medium tabular-nums">{{ money(row.net_minor, ageing.currency) }}</td>
                    </tr>
                </tbody>
                <tfoot class="border-t border-line font-semibold">
                    <tr>
                        <td class="px-4 py-2">{{ t('dealer_sales.ageing.total') }}</td>
                        <td v-for="key in ageing.buckets" :key="key" class="px-3 py-2 text-end tabular-nums">{{ money(ageing.totals.buckets[key], ageing.currency) }}</td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ money(ageing.totals.net_minor, ageing.currency) }}</td>
                    </tr>
                </tfoot>
            </table>
        </section>

        <template v-else-if="dso && rows.length">
            <p class="mb-3 text-[12.5px] text-muted">{{ t('dealer_sales.dso.explain', { days: dso.days }) }}</p>
            <section class="card overflow-x-auto">
                <table class="w-full text-[13.5px]">
                    <thead class="border-b border-line text-[12.5px] text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.territory') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('dealer_sales.fields.owed') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('dealer_sales.dso.delivered', { days: dso.days }) }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.dso.days_owed') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="row in rows" :key="row.territory_id">
                            <td class="px-4 py-2 font-medium">{{ row.territory || '—' }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ money(row.owed_minor, currency) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ money(row.delivered_minor, currency) }}</td>
                            <td class="px-4 py-2 text-end font-semibold tabular-nums">{{ row.dso_days === null ? t('dealer_sales.dso.no_sales') : t('dealer_sales.account.days', { days: formatNumber(row.dso_days) }) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <section v-else-if="health && rows.length" class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.dealer_id">
                    <button type="button" class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-start hover:bg-surface-2" @click="openDealer(row.dealer_id)">
                        <span class="grid size-11 shrink-0 place-items-center rounded-full text-[15px] font-semibold tabular-nums" :class="row.held ? 'bg-bad-soft' : row.warned ? 'bg-warn-soft' : 'bg-ok-soft'">{{ formatNumber(row.score) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('dealer_sales.health.scored', { when: formatDate(row.scored_on) }) }}</span>
                        </span>
                        <AppBadge v-if="row.held" tone="bad" dot><Lock class="size-3.5" aria-hidden="true" /> {{ t('dealer_sales.health.held') }}</AppBadge>
                        <AppBadge v-else-if="row.warned" tone="warn" dot><TriangleAlert class="size-3.5" aria-hidden="true" /> {{ t('dealer_sales.health.warned') }}</AppBadge>
                        <AppBadge v-else tone="ok" dot>{{ t('dealer_sales.health.fine') }}</AppBadge>
                    </button>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
