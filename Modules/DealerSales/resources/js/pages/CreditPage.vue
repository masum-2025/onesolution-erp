<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ShieldCheck, Search } from 'lucide-vue-next';
import { AppTabs, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import CreditRequestRow from '../components/CreditRequestRow.vue';
import { REQUEST_STATUSES } from '../lib';

/**
 * Dealer credit: the credit changes waiting for approval (and past ones) of
 * the dealers the person looks after, approved or sent back by someone other
 * than the one who asked; and finding a dealer to open its credit, prices
 * and deposit.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const tab = ref(route.query.tab === 'dealers' ? 'dealers' : 'requests');
const tabs = computed(() => [
    { key: 'requests', label: t('dealer_sales.credit.requests_tab'), ...(tab.value === 'requests' && status.value === 'pending' && meta.value.total ? { count: meta.value.total } : {}) },
    { key: 'dealers', label: t('dealer_sales.credit.dealers_tab') },
]);
watch(tab, (value) => router.replace({ query: value === 'dealers' ? { tab: 'dealers' } : {} }));

const status = ref('pending');
const page = ref(1);
const requests = useResource(() => ds.creditRequests({ ...(status.value ? { status: status.value } : {}), page: page.value }));
const rows = computed(() => requests.data.value?.data ?? []);
const meta = computed(() => requests.data.value?.meta ?? {});
watch(status, () => { page.value = 1; requests.reload(); });
function goPage(next) {
    page.value = next;
    requests.reload();
}

// Dealers: the first ones by name, or found by name, number or phone.
const search = ref('');
const dealers = useResource(() => ds.dealers({ ...(search.value.trim() ? { q: search.value.trim() } : {}), per_page: 25 }));
const dealerRows = computed(() => dealers.data.value?.data ?? []);
let typing;
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => dealers.reload(), 350);
});

const active = computed(() => (tab.value === 'requests' ? requests : dealers));
const empty = computed(() => (tab.value === 'requests'
    ? { when: !rows.value.length, icon: ShieldCheck, title: t(status.value === 'pending' ? 'dealer_sales.credit.none_waiting' : 'dealer_sales.credit.none'), text: t('dealer_sales.credit.none_text') }
    : { when: !dealerRows.value.length, icon: Search, title: t('dealer_sales.credit.no_dealers'), text: t('dealer_sales.credit.no_dealers_text') }));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.credit" :guide-settings="{ name: 'module-settings', params: { module: 'dealer_sales' } }" :title="t('dealer_sales.credit.title')" :description="t('dealer_sales.credit.text')" width="lg" :resource="active" :empty="empty">
        <template #top>
            <AppTabs v-model="tab" :tabs="tabs" :label="t('dealer_sales.credit.title')" class="mb-4" />
            <div v-if="tab === 'requests'" class="mb-4 flex flex-wrap gap-2 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('dealer_sales.fields.status')">
                    <option value="">{{ t('dealer_sales.common.any_status') }}</option>
                    <option v-for="value in REQUEST_STATUSES" :key="value" :value="value">{{ t(`dealer_sales.request_status.${value}`) }}</option>
                </select>
            </div>
            <label v-else class="relative mb-4 block print:hidden">
                <span class="sr-only">{{ t('dealer_sales.credit.search') }}</span>
                <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('dealer_sales.credit.search')" maxlength="100" />
            </label>
        </template>

        <template v-if="tab === 'requests'">
            <section class="card">
                <ul class="divide-y divide-line">
                    <CreditRequestRow v-for="row in rows" :key="row.id" :row="row" :api="ds" show-dealer @changed="requests.reload()" />
                </ul>
            </section>
            <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
        </template>
        <section v-else class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in dealerRows" :key="row.id">
                    <RouterLink :to="{ name: 'dealer-sales-dealer', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ row.tier_name }} · {{ row.territory_name }}</span>
                        </span>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
