<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Search, Tags } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import PriceListDialog from '../components/PriceListDialog.vue';
import { LIST_STATUSES, listTone } from '../lib';

/**
 * Dealer price lists of the unit and below: by status, or found by number
 * or name; who each one is for (every dealer, a tier and / or territory, or
 * one dealer) and its dates. A new list starts as a draft from here.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('dealer_sales.edit');
const status = ref(route.query.status ?? '');
const search = ref(route.query.q ?? '');
const page = ref(Number(route.query.page) || 1);
const query = () => ({ ...(status.value ? { status: status.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}), page: page.value });
const list = useResource(() => ds.priceLists(query()));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});

let typing;
watch(status, () => { page.value = 1; reload(); });
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => { page.value = 1; reload(); }, 350);
});
function reload() {
    router.replace({ query: { ...(status.value ? { status: status.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}

const adding = ref(false);
function saved(row) {
    adding.value = false;
    router.push({ name: 'dealer-sales-price-list', params: { id: row.id } });
}

/** Who the list is for, in words. */
function forText(row) {
    if (row.for === 'dealer') return t('dealer_sales.lists.for_dealer', { name: row.dealer_name ?? '—' });
    if (row.for === 'group') return [row.tier_name, row.territory_name].filter(Boolean).join(' · ');
    return t('dealer_sales.lists.for_all');
}
const dates = (row) => (row.ends_on ? t('dealer_sales.lists.from_to', { from: formatDate(row.starts_on), to: formatDate(row.ends_on) }) : t('dealer_sales.lists.from', { from: formatDate(row.starts_on) }));

const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.price_lists',
    columns: [
        { key: 'number', label: t('dealer_sales.fields.number') },
        { key: 'name', label: t('dealer_sales.fields.name') },
        { key: 'for', label: t('dealer_sales.fields.for'), value: (row) => forText(row) },
        { key: 'currency', label: t('dealer_sales.fields.currency') },
        { key: 'starts_on', label: t('dealer_sales.fields.starts_on') },
        { key: 'ends_on', label: t('dealer_sales.fields.ends_on') },
        { key: 'status', label: t('dealer_sales.fields.status'), value: (row) => t(`dealer_sales.list_status.${row.status}`) },
    ],
    rows: rows.value,
}));
const filtered = computed(() => !!(status.value || search.value.trim()));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.lists" :guide-settings="{ name: 'module-settings', params: { module: 'dealer_sales' } }" :title="t('dealer_sales.lists.title')" :description="t('dealer_sales.lists.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Tags, title: t(filtered ? 'dealer_sales.lists.empty_filtered' : 'dealer_sales.lists.empty'), text: t(filtered ? 'dealer_sales.lists.empty_filtered_text' : 'dealer_sales.lists.empty_text') }">
        <template #actions>
            <AppButton v-if="mayEdit" variant="primary" :icon="Plus" @click="adding = true">{{ t('dealer_sales.list.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <label class="relative min-w-[12rem] flex-1">
                    <span class="sr-only">{{ t('dealer_sales.lists.search') }}</span>
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('dealer_sales.lists.search')" maxlength="100" />
                </label>
                <select v-model="status" class="field-input w-auto" :aria-label="t('dealer_sales.fields.status')">
                    <option value="">{{ t('dealer_sales.common.any_status') }}</option>
                    <option v-for="value in LIST_STATUSES" :key="value" :value="value">{{ t(`dealer_sales.list_status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'dealer-sales-price-list', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ forText(row) }} · {{ dates(row) }} · {{ row.currency }}</span>
                        </span>
                        <AppBadge :tone="listTone(row.status)" dot>{{ t(`dealer_sales.list_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />

        <PriceListDialog :open="adding" :api="ds" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
