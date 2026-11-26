<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Search, ShoppingCart, X } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import OrderDialog from '../components/OrderDialog.vue';
import { ORDER_STATUSES, money, orderTone } from '../lib';

/**
 * Dealers' primary orders of the unit and below (dealers of the territories
 * the person looks after): by status, or found by number; each with its
 * dealer, warehouse, day, total and state; one dealer's alone when opened
 * from its account (?dealer=). A new order starts as a draft.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('dealer_sales.edit');
const status = ref(route.query.status ?? '');
const search = ref(route.query.q ?? '');
const page = ref(Number(route.query.page) || 1);
const dealer = ref(typeof route.query.dealer === 'string' && route.query.dealer.length === 26 ? route.query.dealer : '');
const filters = () => ({ ...(dealer.value ? { dealer_id: dealer.value } : {}), ...(status.value ? { status: status.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}) });
const list = useResource(() => ds.orders({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});

let typing;
watch(status, () => { page.value = 1; reload(); });
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => { page.value = 1; reload(); }, 350);
});
function reload() {
    router.replace({ query: { ...(dealer.value ? { dealer: dealer.value } : {}), ...(status.value ? { status: status.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}

const adding = ref(false);
function saved(row) {
    adding.value = false;
    router.push({ name: 'dealer-sales-order', params: { id: row.id } });
}

const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.orders',
    columns: [
        { key: 'number', label: t('dealer_sales.fields.number') },
        { key: 'order_on', label: t('dealer_sales.fields.order_on') },
        { key: 'dealer_name', label: t('dealer_sales.fields.dealer') },
        { key: 'warehouse_name', label: t('dealer_sales.fields.warehouse') },
        { key: 'total_minor', label: t('dealer_sales.fields.total'), value: (row) => money(row.total_minor, row.currency) },
        { key: 'status', label: t('dealer_sales.fields.status'), value: (row) => t(`dealer_sales.order_status.${row.status}`) },
    ],
    rows: rows.value,
}));
const filtered = computed(() => !!(status.value || search.value.trim() || dealer.value));
function allDealers() {
    dealer.value = '';
    page.value = 1;
    reload();
}
</script>

<template>
    <PageFrame guide="dealer_sales.guide.orders" :title="t('dealer_sales.orders.title')" :description="t('dealer_sales.orders.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: ShoppingCart, title: t(filtered ? 'dealer_sales.orders.empty_filtered' : 'dealer_sales.orders.empty'), text: t(filtered ? 'dealer_sales.lists.empty_filtered_text' : 'dealer_sales.orders.empty_text') }">
        <template #actions>
            <AppButton v-if="mayEdit" variant="primary" :icon="Plus" @click="adding = true">{{ t('dealer_sales.order.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <label class="relative min-w-[12rem] flex-1">
                    <span class="sr-only">{{ t('dealer_sales.orders.search') }}</span>
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('dealer_sales.orders.search')" maxlength="30" />
                </label>
                <select v-model="status" class="field-input w-auto" :aria-label="t('dealer_sales.fields.status')">
                    <option value="">{{ t('dealer_sales.common.any_status') }}</option>
                    <option v-for="value in ORDER_STATUSES" :key="value" :value="value">{{ t(`dealer_sales.order_status.${value}`) }}</option>
                </select>
                <AppButton v-if="dealer" variant="secondary" size="sm" :icon="X" @click="allDealers">{{ t('dealer_sales.orders.one_dealer', { name: rows[0]?.dealer_name ?? '…' }) }}</AppButton>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'dealer-sales-order', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.dealer_name ?? '—' }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ formatDate(row.order_on) }} · {{ row.warehouse_name ?? '—' }}</span>
                        </span>
                        <span class="text-[14px] font-medium tabular-nums">{{ money(row.total_minor, row.currency) }}</span>
                        <AppBadge :tone="orderTone(row.status)" dot>{{ t(`dealer_sales.order_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />

        <OrderDialog :open="adding" :api="ds" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
