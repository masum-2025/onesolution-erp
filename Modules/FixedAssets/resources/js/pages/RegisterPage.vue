<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Package, Plus, QrCode, Search, Tags } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { nameOf, statusTone } from '../lib';
import AssetDialog from '../components/AssetDialog.vue';
import ScanTag from '../components/ScanTag.vue';

/**
 * The asset register: each asset with its tag, where it is, who has it and
 * what it is worth now. Search by name, tag, serial or room; scan a printed
 * QR to open one; tick some to print their tags. Disposed assets show only
 * when asked for.
 */
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const route = useRoute();
const router = useRouter();
const search = ref(typeof route.query.q === 'string' ? route.query.q : '');
const filter = (key) => computed({
    get: () => (typeof route.query[key] === 'string' ? route.query[key] : ''),
    set: (value) => router.replace({ query: { ...route.query, [key]: value || undefined, page: undefined } }),
});
const status = filter('status');
const category = filter('category_id');
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ q: route.query.q || undefined, status: status.value || undefined, category_id: category.value || undefined, page: page.value, per_page: 25 });
const list = useResource(() => api.assets(query()));
watch(() => [route.query.q, route.query.status, route.query.category_id, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const filtered = computed(() => !!(route.query.q || route.query.status || route.query.category_id));

let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => router.replace({ query: { ...route.query, q: value.trim() || undefined, page: undefined } }), 350);
});

const dialogOpen = ref(false);
watch([() => route.query.new, () => setup.data.value], ([value, data]) => {
    if (value && data && setup.can('manage')) {
        dialogOpen.value = true;
        router.replace({ query: { ...route.query, new: undefined } });
    }
}, { immediate: true });

const scanning = ref(false);
async function open(tag) {
    scanning.value = true;
    try {
        const found = (await api.lookup(tag)).data;
        router.push({ name: 'fixed-assets-asset', params: { id: found.id } });
    } catch (error) {
        toast.error(error.message);
    } finally {
        scanning.value = false;
    }
}

const picked = ref(new Set());
function toggle(id) {
    const next = new Set(picked.value);
    next.has(id) ? next.delete(id) : next.add(id);
    picked.value = next;
}
const printTags = () => router.push({ name: 'fixed-assets-labels', query: { ids: [...picked.value].join(',') } });
const money = (amount, currency) => formatMoney({ amount, currency });

const exported = computed(() => ({
    module: 'fixed_assets',
    page: 'fixed_assets.register',
    columns: [
        { key: 'tag_no', label: t('fixed_assets.fields.tag') },
        { key: 'name', label: t('fixed_assets.fields.name'), value: (asset) => nameOf(asset.name) },
        { key: 'category', label: t('fixed_assets.fields.category'), value: (asset) => nameOf(asset.category?.name) },
        { key: 'unit', label: t('fixed_assets.fields.unit'), value: (asset) => setup.unitName(asset.unit_id) },
        { key: 'location', label: t('fixed_assets.fields.location') },
        { key: 'serial_no', label: t('fixed_assets.fields.serial') },
        { key: 'acquired_on', label: t('fixed_assets.fields.acquired_on'), type: 'date' },
        { key: 'cost_minor', label: t('fixed_assets.fields.cost'), type: 'money' },
        { key: 'accumulated_minor', label: t('fixed_assets.fields.accumulated'), type: 'money' },
        { key: 'book_value_minor', label: t('fixed_assets.fields.book_value'), type: 'money' },
        { key: 'status', label: t('fixed_assets.fields.status'), value: (asset) => t(`fixed_assets.status.${asset.status}`) },
        { key: 'holder', label: t('fixed_assets.fields.holder'), value: (asset) => asset.holder?.name ?? '' },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.assets({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.register" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="t('fixed_assets.register.title')" :description="t('fixed_assets.register.text')" width="xl" :export="exported">
        <template #actions>
            <AppButton v-if="picked.size" :icon="QrCode" @click="printTags">{{ t('fixed_assets.register.print_tags', { n: picked.size }) }}</AppButton>
            <AppButton v-if="setup.can('manage')" variant="primary" :icon="Plus" @click="dialogOpen = true">{{ t('fixed_assets.assets.new') }}</AppButton>
        </template>

        <div class="mb-4 grid gap-3 print:hidden lg:grid-cols-[1fr_auto]">
            <div class="flex flex-wrap gap-2">
                <div class="relative min-w-0 flex-1 sm:max-w-xs">
                    <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('fixed_assets.register.search')" :aria-label="t('fixed_assets.register.search')" />
                </div>
                <select v-model="category" class="field-input w-auto" :aria-label="t('fixed_assets.fields.category')">
                    <option value="">{{ t('fixed_assets.register.all_categories') }}</option>
                    <option v-for="item in setup.categories.value" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                </select>
                <select v-model="status" class="field-input w-auto" :aria-label="t('fixed_assets.fields.status')">
                    <option value="">{{ t('fixed_assets.register.all_kept') }}</option>
                    <option v-for="value in ['in_use', 'in_store', 'under_repair', 'disposed']" :key="value" :value="value">{{ t(`fixed_assets.status.${value}`) }}</option>
                </select>
            </div>
            <ScanTag class="lg:w-80" :busy="scanning" @tag="open" />
        </div>

        <div v-if="setup.data.value && !setup.categories.value.length && setup.can('manage')" class="card mb-4 flex flex-wrap items-center justify-between gap-3 p-4">
            <p class="text-[13.5px] text-fg-2">{{ t('fixed_assets.register.no_categories') }}</p>
            <AppButton :icon="Tags" @click="router.push({ name: 'fixed-assets-categories' })">{{ t('fixed_assets.register.set_categories') }}</AppButton>
        </div>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="Package" :title="t(filtered ? 'fixed_assets.register.none_found' : 'fixed_assets.register.empty_title')" :text="t(setup.can('manage') ? 'fixed_assets.register.empty_text_manage' : 'fixed_assets.register.empty_text')">
                <AppButton v-if="setup.can('manage') && !filtered" variant="primary" :icon="Plus" @click="dialogOpen = true">{{ t('fixed_assets.assets.new') }}</AppButton>
            </EmptyState>
        </div>
        <template v-else>
            <div class="card overflow-x-auto">
                <table class="w-full text-[13.5px]">
                    <thead class="bg-surface-2 text-start text-[12px] text-muted">
                        <tr>
                            <th class="w-8 px-3 py-2 print:hidden"><span class="sr-only">{{ t('fixed_assets.register.pick') }}</span></th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('fixed_assets.fields.name') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('fixed_assets.fields.where') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('fixed_assets.fields.holder') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('fixed_assets.fields.book_value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="asset in rows" :key="asset.id" class="border-t border-line align-top">
                            <td class="px-3 py-2.5 print:hidden">
                                <input type="checkbox" class="size-4" :checked="picked.has(asset.id)" :aria-label="t('fixed_assets.register.pick_one', { tag: asset.tag_no })" @change="toggle(asset.id)" />
                            </td>
                            <td class="px-3 py-2.5">
                                <RouterLink :to="{ name: 'fixed-assets-asset', params: { id: asset.id } }" class="font-medium text-fg hover:text-brand">{{ nameOf(asset.name) }}</RouterLink>
                                <p class="text-[12px] text-muted"><span class="tabular" dir="ltr">{{ asset.tag_no }}</span> · {{ nameOf(asset.category?.name) }}</p>
                            </td>
                            <td class="px-3 py-2.5 text-fg-2">{{ [setup.unitName(asset.unit_id), asset.location].filter(Boolean).join(' · ') }}</td>
                            <td class="px-3 py-2.5">
                                <span v-if="asset.holder" class="text-fg-2">{{ asset.holder.name }}</span>
                                <AppBadge v-else :tone="statusTone(asset.status)">{{ t(`fixed_assets.status.${asset.status}`) }}</AppBadge>
                            </td>
                            <td class="px-3 py-2.5 text-end tabular">
                                {{ money(asset.book_value_minor, asset.currency) }}
                                <p class="text-[11.5px] text-muted">{{ t('fixed_assets.register.of_cost', { amount: money(asset.cost_minor, asset.currency) }) }}</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ListPager class="mt-4 print:hidden" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>

        <AssetDialog :open="dialogOpen" @close="dialogOpen = false" @saved="dialogOpen = false; list.reload()" @conflict="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
