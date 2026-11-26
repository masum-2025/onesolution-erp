<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Search, Store } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { dealerApi } from '../api';
import DealerDialog from '../components/DealerDialog.vue';
import { STATUSES, statusTone, treeOrder } from '../lib';

/**
 * Distributors, dealers and retailers of the unit and below, in the
 * territories the person looks after: by status, kind and territory, or
 * found by name, number or phone; a new one from here. On a phone each
 * dealer is a card-like row.
 */
const dn = dealerApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('dealer_network.edit');
const status = ref(route.query.status ?? '');
const tierId = ref(route.query.tier ?? '');
const territoryId = ref(route.query.territory ?? '');
const search = ref(route.query.q ?? '');
const page = ref(Number(route.query.page) || 1);
const query = () => ({
    ...(status.value ? { status: status.value } : {}), ...(tierId.value ? { tier_id: tierId.value } : {}),
    ...(territoryId.value ? { territory_id: territoryId.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}), page: page.value,
});
const list = useResource(() => dn.dealers(query()));
const lookups = useResource(() => dn.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const territories = computed(() => treeOrder(look.value?.territories ?? []));

let typing;
watch([status, tierId, territoryId], () => { page.value = 1; reload(); });
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => { page.value = 1; reload(); }, 350);
});
function reload() {
    router.replace({ query: {
        ...(status.value ? { status: status.value } : {}), ...(tierId.value ? { tier: tierId.value } : {}), ...(territoryId.value ? { territory: territoryId.value } : {}),
        ...(search.value.trim() ? { q: search.value.trim() } : {}), ...(page.value > 1 ? { page: page.value } : {}),
    } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}

const adding = ref(false);
function saved(row) {
    adding.value = false;
    router.push({ name: 'dealer-network-dealer', params: { id: row.id } });
}

const exported = computed(() => ({
    module: 'dealer_network',
    page: 'dealer_network.dealers',
    columns: [
        { key: 'number', label: t('dealer_network.fields.number') },
        { key: 'name', label: t('dealer_network.fields.name') },
        { key: 'tier_name', label: t('dealer_network.fields.tier') },
        { key: 'territory_name', label: t('dealer_network.fields.territory') },
        { key: 'parent_dealer_name', label: t('dealer_network.fields.parent_dealer') },
        { key: 'owner_name', label: t('dealer_network.fields.owner_name') },
        { key: 'phone', label: t('dealer_network.fields.phone') },
        { key: 'outlet_class', label: t('dealer_network.fields.outlet_class') },
        { key: 'status', label: t('dealer_network.fields.status'), value: (row) => t(`dealer_network.status.${row.status}`) },
    ],
    rows: rows.value,
}));
const filtered = computed(() => !!(status.value || tierId.value || territoryId.value || search.value.trim()));
</script>

<template>
    <PageFrame guide="dealer_network.guide.dealers" :guide-settings="{ name: 'module-settings', params: { module: 'dealer_network' } }" :title="t('dealer_network.dealers.title')" :description="t('dealer_network.dealers.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Store, title: t(filtered ? 'dealer_network.dealers.empty_filtered' : 'dealer_network.dealers.empty'), text: t(filtered ? 'dealer_network.dealers.empty_filtered_text' : 'dealer_network.dealers.empty_text') }">
        <template #actions>
            <AppButton v-if="mayEdit" variant="primary" :icon="Plus" :disabled="!look" @click="adding = true">{{ t('dealer_network.dealer.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <label class="relative min-w-[12rem] flex-1">
                    <span class="sr-only">{{ t('dealer_network.dealers.search') }}</span>
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('dealer_network.dealers.search')" maxlength="100" />
                </label>
                <select v-model="status" class="field-input w-auto" :aria-label="t('dealer_network.fields.status')">
                    <option value="">{{ t('dealer_network.common.any_status') }}</option>
                    <option v-for="value in STATUSES" :key="value" :value="value">{{ t(`dealer_network.status.${value}`) }}</option>
                </select>
                <select v-model="tierId" class="field-input w-auto" :aria-label="t('dealer_network.fields.tier')">
                    <option value="">{{ t('dealer_network.common.any_tier') }}</option>
                    <option v-for="row in look?.tiers ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                </select>
                <select v-model="territoryId" class="field-input w-auto max-w-full" :aria-label="t('dealer_network.fields.territory')">
                    <option value="">{{ t('dealer_network.common.any_territory') }}</option>
                    <option v-for="row in territories" :key="row.id" :value="row.id">{{ '— '.repeat(row.depth) }}{{ row.name }}</option>
                </select>
            </div>
            <p v-if="look && !look.all_territories" class="mb-3 text-[12.5px] text-muted">{{ t('dealer_network.dealers.own_territories') }}</p>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'dealer-network-dealer', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}<template v-if="row.owner_name"> · <span class="font-normal text-muted">{{ row.owner_name }}</span></template></span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ row.tier_name }} · {{ row.territory_name }}
                                <template v-if="row.parent_dealer_name"> · {{ t('dealer_network.dealers.served_by', { name: row.parent_dealer_name }) }}</template>
                                <template v-if="row.phone"> · <span dir="ltr">{{ row.phone }}</span></template>
                            </span>
                        </span>
                        <AppBadge v-if="row.outlet_class" tone="brand">{{ t(`dealer_network.classes.${row.outlet_class}`) }}</AppBadge>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`dealer_network.status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />

        <DealerDialog :open="adding" :api="dn" :look="look" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
