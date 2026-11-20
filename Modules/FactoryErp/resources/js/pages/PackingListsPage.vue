<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Box, PackageCheck, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { cubicMetres, kilograms, packingTone } from '../lib';

/**
 * Packing lists of the unit's orders: drafts first to finish, confirmed
 * ones wait for a shipment. A new one with the packing permission (or
 * production, when the company allows it); carton types for the manager.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const status = ref(typeof route.query.status === 'string' ? route.query.status : 'all');
const tabs = computed(() => ['all', 'draft', 'confirmed', 'shipped', 'cancelled'].map((key) => ({ key, label: t(`factory_erp.packing.tabs.${key}`) })));
const list = useResource(() => api.packingLists(status.value === 'all' ? {} : { status: status.value }));
watch(status, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.packing',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'order_number', label: t('factory_erp.packing.order') },
        { key: 'po_number', label: t('factory_erp.packing.po') },
        { key: 'method', label: t('factory_erp.packing.method'), value: (row) => t(`factory_erp.packing.methods.${row.method}`) },
        { key: 'cartons', label: t('factory_erp.packing.cartons'), type: 'number' },
        { key: 'pieces', label: t('factory_erp.packing.pieces'), type: 'number' },
        { key: 'net_grams', label: t('factory_erp.packing.net_kg'), value: (row) => kilograms(row.net_grams) },
        { key: 'gross_grams', label: t('factory_erp.packing.gross_kg'), value: (row) => kilograms(row.gross_grams) },
        { key: 'volume_cm3', label: t('factory_erp.packing.cbm'), value: (row) => cubicMetres(row.volume_cm3) },
        { key: 'status', label: t('factory_erp.packing.status'), value: (row) => t(`factory_erp.packing.statuses.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.packing" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.packing.title')" :description="t('factory_erp.packing.text')" width="full" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="Box" :to="{ name: 'fac-carton-types' }">{{ t('factory_erp.cartons.title') }}</AppButton>
            <AppButton v-if="setup.can('pack')" variant="primary" :icon="Plus" :to="{ name: 'fac-packing-new' }">{{ t('factory_erp.packing.new') }}</AppButton>
        </template>
        <AppTabs v-model="status" :tabs="tabs" :label="t('factory_erp.packing.title')" class="mb-4" />
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!rows.length" class="card">
            <EmptyState :icon="PackageCheck" :title="t('factory_erp.packing.empty_title')" :text="meta?.can_pack ? t('factory_erp.packing.empty_text') : t('factory_erp.packing.empty_text_view')" />
        </section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="row in rows" :key="row.id">
                <RouterLink :to="{ name: 'fac-packing-one', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-subtle">
                    <span class="font-mono text-[13px] font-semibold text-brand" dir="ltr">{{ row.number }}</span>
                    <span class="min-w-0 flex-1 truncate text-[13.5px] font-medium text-fg">
                        {{ row.order_number }}<span v-if="row.po_number" class="text-muted"> · {{ t('factory_erp.packing.po_of', { po: row.po_number }) }}</span>
                    </span>
                    <span class="text-[12.5px] text-muted">{{ t(`factory_erp.packing.methods.${row.method}`) }}</span>
                    <span class="text-[12.5px] text-muted">{{ t('factory_erp.packing.cartons_pieces', { cartons: formatNumber(row.cartons), pieces: formatNumber(row.pieces) }) }}</span>
                    <span class="text-[12.5px] text-muted">{{ t('factory_erp.packing.gross_of', { kg: formatNumber(kilograms(row.gross_grams)) }) }}</span>
                    <AppBadge :tone="packingTone(row.status)" dot>{{ t(`factory_erp.packing.statuses.${row.status}`) }}</AppBadge>
                </RouterLink>
            </li>
        </ul>
    </PageFrame>
</template>
