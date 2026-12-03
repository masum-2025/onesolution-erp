<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, HandCoins, Lock, LockOpen, Pencil, Plus, ShoppingCart, Tags, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, DateInput, PageFrame, confirmAction, localToday, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization, session } from '@/lib/session';
import { formatDate, formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import CollectionDialog from '../components/CollectionDialog.vue';
import CreditChangeDialog from '../components/CreditChangeDialog.vue';
import CreditRequestRow from '../components/CreditRequestRow.vue';
import DepositDialog from '../components/DepositDialog.vue';
import HealthPanel from '../components/HealthPanel.vue';
import LedgerView from '../components/LedgerView.vue';
import OrderDialog from '../components/OrderDialog.vue';
import PriceTable from '../components/PriceTable.vue';
import SuggestedOrder from '../components/SuggestedOrder.vue';
import { money } from '../lib';

/**
 * One dealer's account in Dealer sales: credit (limit, owed, left, days and
 * where they come from, hold and why) with changes asked and approved by
 * someone else; its prices on a day as a waterfall; and its security
 * deposit (entries never changed, a wrong one undone with a reason); and
 * the order it should place to hold its stock norm days (DL-2); its
 * statement between two days and its health score (DL-3).
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const TABS = ['credit', 'ledger', 'health', 'prices', 'deposits', 'suggested'];
const tab = ref(TABS.includes(route.query.tab) ? route.query.tab : 'credit');
watch(tab, (value) => router.replace({ query: value === 'credit' ? {} : { tab: value } }));
const tabs = computed(() => TABS.map((key) => ({ key, label: t(`dealer_sales.account.${key}_tab`) })));

const account = useResource(() => ds.credit(route.params.id));
const lookups = useResource(() => ds.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const data = computed(() => account.data.value?.data ?? null);
const dealer = computed(() => data.value?.dealer ?? null);
const credit = computed(() => data.value?.credit ?? null);
const pending = computed(() => (data.value?.requests ?? []).some((row) => row.status === 'pending'));
const mayEdit = can('dealer_sales.edit');
const hasNetwork = computed(() => (session.me?.modules ?? []).includes('dealer_network') && can('dealer_network.view'));

const changing = ref(null);
function changed() {
    changing.value = null;
    account.reload();
}
const usedPct = computed(() => (credit.value?.limit_minor ? Math.min(100, Math.round((credit.value.owed_minor * 100) / credit.value.limit_minor)) : 0));

// Prices on a day (today by default).
const day = ref(localToday());
const prices = useResource(() => ds.prices(route.params.id, { on: day.value }), { immediate: false });
const priceRows = computed(() => prices.data.value?.data ?? []);
watch([tab, day], ([value]) => { if (value === 'prices' && day.value) prices.reload(); }, { immediate: true });

// Deposits.
const deposits = useResource(() => ds.deposits(route.params.id), { immediate: false });
const depositData = computed(() => deposits.data.value?.data ?? null);
watch(tab, (value) => { if (value === 'deposits' && !deposits.data.value) deposits.reload(); }, { immediate: true });
const mayDeposit = can('dealer_sales.deposits');
const recording = ref(false);
const reversing = ref(null);
function recorded(result) {
    recording.value = false;
    deposits.data.value = { data: result };
    account.reload();
}
async function reverse(entry) {
    const confirmed = await confirmAction({
        title: t('dealer_sales.deposits.undo_title'),
        message: t('dealer_sales.deposits.undo_text', { amount: money(entry.amount_minor, entry.currency), kind: t(`dealer_sales.deposit_kinds.${entry.kind}`) }),
        confirmLabel: t('dealer_sales.deposits.undo'), reason: 'required', danger: true,
    });
    if (!confirmed) return;
    reversing.value = entry.id;
    try {
        const { data: result } = await ds.reverseDeposit(dealer.value.id, entry.id, { reason: confirmed.reason });
        deposits.data.value = { data: result };
        toast.success(t('dealer_sales.deposits.undone'));
        account.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        reversing.value = null;
    }
}
// Suggested order, and a new order from it (or empty).
const suggested = useResource(() => ds.suggested(route.params.id), { immediate: false });
watch(tab, (value) => { if (value === 'suggested' && !suggested.data.value) suggested.reload(); }, { immediate: true });
const ordering = ref(false);
const startLines = ref(null);
function newOrder(lines = null) {
    startLines.value = lines;
    ordering.value = true;
}
function ordered(order) {
    ordering.value = false;
    router.push({ name: 'dealer-sales-order', params: { id: order.id } });
}

// Statement between two days (this month so far by default) and health score.
const ledgerFrom = ref(localToday().slice(0, 8) + '01');
const ledgerTo = ref(localToday());
const ledger = useResource(() => ds.ledger(route.params.id, { from: ledgerFrom.value, to: ledgerTo.value }), { immediate: false });
watch([tab, ledgerFrom, ledgerTo], ([value]) => {
    if (value === 'ledger' && ledgerFrom.value && ledgerTo.value && ledgerFrom.value <= ledgerTo.value) ledger.reload();
}, { immediate: true });
const health = useResource(() => ds.health(route.params.id), { immediate: false });
watch(tab, (value) => { if (value === 'health' && !health.data.value) health.reload(); }, { immediate: true });
const mayCollect = can('dealer_sales.collect');
const collecting = ref(false);
function collected(row) {
    collecting.value = false;
    router.push({ name: 'dealer-sales-collections', query: { dealer: dealer.value.id, open: row.id } });
}

const ledgerExport = computed(() => {
    const statement = ledger.data.value?.data;
    if (tab.value !== 'ledger' || !statement?.books) return null;
    const cur = statement.currency;
    return {
        module: 'dealer_sales',
        page: 'dealer_sales.dealer_ledger',
        columns: [
            { key: 'date', label: t('dealer_sales.ledger.date'), value: (row) => formatDate(row.date) },
            { key: 'kind', label: t('dealer_sales.ledger.entry'), value: (row) => t(`dealer_sales.ledger_kinds.${row.kind}`) },
            { key: 'number', label: t('dealer_sales.fields.number') },
            { key: 'due_date', label: t('dealer_sales.ledger.due'), value: (row) => (row.due_date ? formatDate(row.due_date) : '') },
            { key: 'amount_minor', label: t('dealer_sales.fields.amount'), value: (row) => money(row.amount_minor, cur) },
            { key: 'balance_minor', label: t('dealer_sales.ledger.balance'), value: (row) => money(row.balance_minor, cur) },
        ],
        rows: statement.books.rows,
    };
});
const exported = computed(() => ledgerExport.value ?? (tab.value !== 'prices' ? null : {
    module: 'dealer_sales',
    page: 'dealer_sales.dealer_prices',
    columns: ['sku', 'item_name', 'list_price_minor', 'trade_discount_minor', 'dealer_price_minor', 'scheme_discount_minor', 'net_price_minor', 'retail_price_minor', 'margin_minor', 'price_list_number']
        .map((key) => ({ key, label: t(`dealer_sales.export.${key}`), ...(key.endsWith('_minor') ? { value: (row) => money(row[key], row.currency) } : {}) })),
    rows: priceRows.value,
}));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.account" :title="dealer?.name ?? t('dealer_sales.account.title')" :description="dealer ? `${dealer.number} · ${t('dealer_sales.account.title')}` : ''" width="xl" :resource="account" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'dealer-sales-credit', query: { tab: 'dealers' } }">{{ t('dealer_sales.credit.title') }}</AppButton>
            <AppButton v-if="hasNetwork && dealer" variant="secondary" :to="{ name: 'dealer-network-dealer', params: { id: dealer.id } }">{{ t('dealer_sales.account.dealer_record') }}</AppButton>
            <AppButton variant="secondary" :to="{ name: 'dealer-sales-orders', query: { dealer: dealer?.id } }">{{ t('dealer_sales.account.orders') }}</AppButton>
            <AppButton variant="secondary" :to="{ name: 'dealer-sales-collections', query: { dealer: dealer?.id } }">{{ t('dealer_sales.account.collections') }}</AppButton>
            <AppButton v-if="mayCollect && dealer?.status === 'active'" variant="secondary" :icon="HandCoins" @click="collecting = true">{{ t('dealer_sales.collections.new') }}</AppButton>
            <AppButton v-if="mayEdit && dealer?.status === 'active'" variant="primary" :icon="ShoppingCart" @click="newOrder()">{{ t('dealer_sales.order.new') }}</AppButton>
        </template>

        <template v-if="data">
            <AppTabs v-model="tab" :tabs="tabs" :label="t('dealer_sales.account.title')" class="mb-4" />

            <template v-if="tab === 'credit'">
                <p v-if="credit.on_hold" class="mb-4 flex items-start gap-2 rounded-md bg-bad-soft px-4 py-3 text-[13.5px]">
                    <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>{{ t('dealer_sales.account.on_hold', { reason: credit.hold_reason ?? '—', when: formatDateTime(credit.held_at) }) }}</span>
                </p>
                <section class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.credit_limit') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(credit.limit_minor, credit.currency) }}</p></div>
                    <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.owed') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(credit.owed_minor, credit.currency) }}</p>
                        <div v-if="credit.limit_minor" class="mt-2 h-1.5 rounded-full bg-surface-2" role="progressbar" :aria-valuenow="usedPct" aria-valuemin="0" aria-valuemax="100" :aria-label="t('dealer_sales.account.used', { pct: usedPct })">
                            <div class="h-1.5 rounded-full" :class="usedPct >= 100 ? 'bg-bad' : usedPct >= 80 ? 'bg-warn' : 'bg-ok'" :style="{ inlineSize: `${usedPct}%` }" />
                        </div>
                        <p v-if="credit.limit_minor" class="mt-1 text-[12px] text-muted">{{ t('dealer_sales.account.used', { pct: usedPct }) }}</p></div>
                    <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.available') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(credit.available_minor, credit.currency) }}</p></div>
                    <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.fields.credit_days') }}</p><p class="text-[18px] font-semibold">{{ t('dealer_sales.account.days', { days: credit.credit_days }) }}</p>
                        <p class="text-[12px] text-muted">{{ t(`dealer_sales.account.days_from_${credit.credit_days_source}`) }}</p></div>
                </section>
                <section class="card mb-5 p-5">
                    <div class="flex flex-wrap items-center gap-2 text-[13px]">
                        <span class="text-muted">{{ t('dealer_sales.account.check_mode') }}</span>
                        <AppBadge :tone="credit.check_mode === 'block' ? 'bad' : credit.check_mode === 'warn' ? 'warn' : 'neutral'">{{ t(`dealer_sales.check_modes.${credit.check_mode}`) }}</AppBadge>
                        <span class="text-muted">· {{ t('dealer_sales.account.deposit_held', { amount: money(data.deposit_minor, credit.currency) }) }}</span>
                    </div>
                    <p v-if="pending" class="mt-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('dealer_sales.account.pending') }}</p>
                    <div v-if="mayEdit && !pending && dealer.status !== 'closed'" class="mt-4 flex flex-wrap gap-2 print:hidden">
                        <AppButton variant="secondary" :icon="Pencil" @click="changing = 'terms'">{{ t('dealer_sales.credit.terms') }}</AppButton>
                        <AppButton v-if="!credit.on_hold" variant="secondary" :icon="Lock" @click="changing = 'hold'">{{ t('dealer_sales.credit.hold') }}</AppButton>
                        <AppButton v-else variant="secondary" :icon="LockOpen" @click="changing = 'release'">{{ t('dealer_sales.credit.release') }}</AppButton>
                    </div>
                </section>
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.account.history') }}</h2>
                    <p v-if="!data.requests.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.account.no_history') }}</p>
                    <ul v-else class="divide-y divide-line">
                        <CreditRequestRow v-for="row in data.requests" :key="row.id" :row="row" :api="ds" @changed="account.reload()" />
                    </ul>
                </section>
            </template>

            <template v-else-if="tab === 'prices'">
                <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
                    <label class="text-[13px]">
                        <span class="mb-1 block text-muted">{{ t('dealer_sales.account.prices_on') }}</span>
                        <DateInput v-model="day" />
                    </label>
                </div>
                <section class="card">
                    <p v-if="prices.loading.value && !priceRows.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
                    <p v-else-if="prices.error.value" class="px-5 py-4 text-[13px] text-bad">{{ prices.error.value.message }}</p>
                    <div v-else-if="!priceRows.length" class="px-5 py-6 text-center">
                        <Tags class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
                        <p class="text-[14px] font-medium">{{ t('dealer_sales.account.no_prices') }}</p>
                        <p class="text-[13px] text-muted">{{ t('dealer_sales.account.no_prices_text') }}</p>
                    </div>
                    <PriceTable v-else :rows="priceRows" show-list />
                </section>
            </template>

            <LedgerView v-else-if="tab === 'ledger'" v-model:from="ledgerFrom" v-model:to="ledgerTo" :data="ledger.data.value?.data ?? null" :loading="ledger.loading.value" :error="ledger.error.value" />

            <template v-else-if="tab === 'health'">
                <p v-if="health.loading.value && !health.data.value" class="card px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
                <p v-else-if="health.error.value" class="card px-5 py-4 text-[13px] text-bad">{{ health.error.value.message }}</p>
                <HealthPanel v-else :data="health.data.value?.data ?? null" :currency="credit.currency" />
            </template>

            <template v-else-if="tab === 'suggested'">
                <p v-if="suggested.loading.value && !suggested.data.value" class="card px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
                <p v-else-if="suggested.error.value" class="card px-5 py-4 text-[13px] text-bad">{{ suggested.error.value.message }}</p>
                <SuggestedOrder v-else :data="suggested.data.value?.data ?? null" :may-order="mayEdit && dealer.status === 'active'" @order="newOrder" />
            </template>

            <template v-else>
                <section class="card mb-5 flex flex-wrap items-center gap-3 p-5">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[12.5px] text-muted">{{ t('dealer_sales.deposits.balance') }}</span>
                        <span class="text-[18px] font-semibold tabular-nums">{{ money(depositData?.balance_minor ?? data.deposit_minor, depositData?.currency ?? credit.currency) }}</span>
                    </span>
                    <AppButton v-if="mayDeposit && dealer.status !== 'closed'" variant="primary" :icon="Plus" :disabled="!depositData" @click="recording = true">{{ t('dealer_sales.deposits.new') }}</AppButton>
                </section>
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.deposits.entries') }}</h2>
                    <p v-if="deposits.loading.value && !depositData" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
                    <p v-else-if="deposits.error.value" class="px-5 py-4 text-[13px] text-bad">{{ deposits.error.value.message }}</p>
                    <p v-else-if="!depositData?.entries.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.deposits.empty') }}</p>
                    <ul v-else class="divide-y divide-line">
                        <li v-for="entry in depositData.entries" :key="entry.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3" :class="entry.is_reversed ? 'opacity-60' : ''">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ t(entry.reverses_id ? 'dealer_sales.deposits.reversal' : `dealer_sales.deposit_kinds.${entry.kind}`) }} · <span class="tabular-nums">{{ money(entry.amount_minor, entry.currency) }}</span></span>
                                <span class="block text-[12.5px] text-muted">{{ formatDate(entry.entry_on) }}<template v-if="entry.method"> · {{ t(`dealer_sales.deposit_methods.${entry.method}`) }}</template><template v-if="entry.reference"> · <span dir="ltr">{{ entry.reference }}</span></template><template v-if="entry.recorded_by"> · {{ entry.recorded_by }}</template></span>
                                <span v-if="entry.note" class="block text-[12.5px] text-muted">{{ entry.note }}</span>
                            </span>
                            <AppBadge v-if="entry.is_reversed" tone="neutral">{{ t('dealer_sales.deposits.is_undone') }}</AppBadge>
                            <AppButton v-else-if="mayDeposit && !entry.reverses_id" size="sm" variant="ghost" :icon="Undo2" :loading="reversing === entry.id" @click="reverse(entry)">{{ t('dealer_sales.deposits.undo') }}</AppButton>
                        </li>
                    </ul>
                </section>
            </template>
        </template>

        <CreditChangeDialog :open="!!changing" :kind="changing ?? 'terms'" :api="ds" :dealer="dealer" :credit="credit" @close="changing = null" @saved="changed" />
        <OrderDialog :open="ordering" :api="ds" :dealer="dealer" :start-lines="startLines" @close="ordering = false" @saved="ordered" />
        <CollectionDialog :open="collecting" :api="ds" :look="look" :dealer="dealer" @close="collecting = false" @saved="collected" />
        <DepositDialog :open="recording" :api="ds" :dealer="dealer" :look="look" :balance="depositData?.balance_minor ?? 0" :currency="depositData?.currency ?? credit?.currency" @close="recording = false" @saved="recorded" />
    </PageFrame>
</template>
