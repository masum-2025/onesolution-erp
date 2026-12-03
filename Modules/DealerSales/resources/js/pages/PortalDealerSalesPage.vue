<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Lock, Store, Tags } from 'lucide-vue-next';
import { PageFrame, localToday } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalDealerSalesApi } from '../api';
import LedgerView from '../components/LedgerView.vue';
import PortalOrders from '../components/PortalOrders.vue';
import PriceTable from '../components/PriceTable.vue';
import { money } from '../lib';

/**
 * A dealer in the client's portal (B2B2C): its own prices today (with the
 * waterfall and its margin), its credit (limit, owed, left, days, hold and
 * why), its security deposit, its orders (DL-2) and its statement (DL-3). Staff names and other dealers never come
 * here; the server picks the dealer from the portal record alone.
 */
const route = useRoute();
const resource = useResource(() => portalDealerSalesApi.show(route.params.record));
const data = computed(() => resource.data.value?.data ?? null);
const credit = computed(() => data.value?.credit ?? null);

// Its own statement between two days (this month so far by default).
const from = ref(localToday().slice(0, 8) + '01');
const to = ref(localToday());
const statement = useResource(() => portalDealerSalesApi.statement(route.params.record, { from: from.value, to: to.value }));
watch([from, to], () => { if (from.value && to.value && from.value <= to.value) statement.reload(); });
</script>

<template>
    <PageFrame guide="dealer_sales.guide.portal" :title="t('dealer_sales.portal.title')" :description="data ? t('dealer_sales.portal.text', { name: data.dealer.name, company: data.company }) : ''" width="xl" :resource="resource"
               :not-found="{ icon: Store, title: t('dealer_sales.portal.no_dealer') }">
        <template v-if="data">
            <p v-if="credit.on_hold" class="mb-4 flex items-start gap-2 rounded-md bg-bad-soft px-4 py-3 text-[13.5px]">
                <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>{{ t('dealer_sales.portal.on_hold', { reason: credit.hold_reason ?? '—' }) }}</span>
            </p>
            <section class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.credit_limit') }}</p><p class="text-[17px] font-semibold tabular-nums">{{ money(credit.limit_minor, credit.currency) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.owed') }}</p><p class="text-[17px] font-semibold tabular-nums">{{ money(credit.owed_minor, credit.currency) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.available') }}</p><p class="text-[17px] font-semibold tabular-nums">{{ money(credit.available_minor, credit.currency) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.credit_days') }}</p><p class="text-[17px] font-semibold">{{ t('dealer_sales.account.days', { days: credit.credit_days }) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.deposits.balance') }}</p><p class="text-[17px] font-semibold tabular-nums">{{ money(data.deposit.balance_minor, data.deposit.currency) }}</p></div>
            </section>

            <PortalOrders :record="route.params.record" />

            <section class="mb-5">
                <h2 class="mb-3 text-[15px] font-semibold">{{ t('dealer_sales.portal.statement') }}</h2>
                <LedgerView v-model:from="from" v-model:to="to" :data="statement.data.value?.data ?? null" :loading="statement.loading.value" :error="statement.error.value" />
            </section>

            <section class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.portal.prices') }}</h2>
                <div v-if="!data.prices.length" class="px-5 py-6 text-center">
                    <Tags class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
                    <p class="text-[13.5px] text-muted">{{ t('dealer_sales.portal.no_prices') }}</p>
                </div>
                <PriceTable v-else :rows="data.prices" />
            </section>

            <section v-if="data.deposit.entries.length" class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.deposits.entries') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="entry in data.deposit.entries" :key="entry.id" class="flex flex-wrap items-center gap-x-4 px-5 py-3 text-[13.5px]" :class="entry.is_reversed ? 'opacity-60' : ''">
                        <span class="min-w-0 flex-1">{{ t(entry.reverses_id ? 'dealer_sales.deposits.reversal' : `dealer_sales.deposit_kinds.${entry.kind}`) }} · {{ formatDate(entry.entry_on) }}</span>
                        <span class="font-medium tabular-nums">{{ money(entry.amount_minor, entry.currency) }}</span>
                    </li>
                </ul>
            </section>
        </template>
    </PageFrame>
</template>
