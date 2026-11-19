<script setup>
import { computed, ref, watch } from 'vue';
import { PackageCheck, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { decisionTone, per100 } from '../incoming';

/**
 * Incoming inspection: lots of material checked when they come in (4-point
 * for roll goods, an AQL sample for trims, or by eye). Lots waiting for a
 * decision first; a new inspection with factory_erp.qc.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const decision = ref('pending');
const tabs = computed(() => ['pending', 'all', 'accept', 'deviation', 'hold', 'reject'].map((key) => ({ key, label: t(`factory_erp.incoming.tabs.${key}`) })));
const list = useResource(() => api.incomingList(decision.value === 'all' ? {} : { decision: decision.value }));
watch(decision, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.incoming',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'inspected_on', label: t('factory_erp.incoming.inspected_on'), type: 'date' },
        { key: 'item', label: t('factory_erp.incoming.item'), value: (row) => row.item ? `${row.item.sku} ${row.item.name}` : '' },
        { key: 'supplier', label: t('factory_erp.incoming.supplier'), value: (row) => row.supplier?.name ?? '' },
        { key: 'lot_no', label: t('factory_erp.incoming.lot_no') },
        { key: 'method', label: t('factory_erp.incoming.method'), value: (row) => t(`factory_erp.incoming.methods.${row.method}`) },
        { key: 'sample', label: t('factory_erp.incoming.sample'), type: 'number' },
        { key: 'defects', label: t('factory_erp.incoming.defects'), type: 'number' },
        { key: 'points', label: t('factory_erp.incoming.per_100'), value: (row) => row.method === 'four_point' ? per100(row.points_per_100_bp) : '' },
        { key: 'result', label: t('factory_erp.incoming.result'), value: (row) => t(`factory_erp.incoming.results.${row.result}`) },
        { key: 'decision', label: t('factory_erp.incoming.decision'), value: (row) => row.decision ? t(`factory_erp.incoming.decisions.${row.decision}`) : t('factory_erp.incoming.waiting') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.incoming" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.incoming.title')" :description="t('factory_erp.incoming.text')" width="full" :export="exported">
        <template v-if="setup.can('qc')" #actions>
            <AppButton variant="primary" :icon="Plus" :to="{ name: 'fac-incoming-new' }">{{ t('factory_erp.incoming.new') }}</AppButton>
        </template>
        <AppTabs v-model="decision" :tabs="tabs" :label="t('factory_erp.incoming.title')" class="mb-4" />
        <p v-if="meta?.pending && decision !== 'pending'" class="mb-3 text-[13px] text-warn-fg">{{ t('factory_erp.incoming.pending_count', { count: formatNumber(meta.pending) }) }}</p>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!rows.length" class="card"><EmptyState :icon="PackageCheck" :title="t('factory_erp.incoming.empty_title')" :text="decision === 'pending' ? t('factory_erp.incoming.empty_text') : ''" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="row in rows" :key="row.id">
                <RouterLink :to="{ name: 'fac-incoming-one', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-subtle" :class="row.voided_at ? 'opacity-60' : ''">
                    <span class="font-mono text-[13px] font-semibold text-brand" dir="ltr">{{ row.number }}</span>
                    <span class="min-w-0 flex-1 truncate text-[13px]">
                        <span class="font-medium text-fg">{{ row.item?.name ?? '—' }}</span>
                        <span class="text-muted"> · {{ row.supplier?.name ?? t('factory_erp.incoming.no_supplier') }}<template v-if="row.lot_no"> · {{ row.lot_no }}</template></span>
                    </span>
                    <span class="text-[12.5px] text-muted">{{ t(`factory_erp.incoming.methods.${row.method}`) }}</span>
                    <span v-if="row.method === 'four_point'" class="tabular text-[12.5px] text-muted">{{ t('factory_erp.incoming.points_short', { value: per100(row.points_per_100_bp), max: row.points_max }) }}</span>
                    <span v-else class="tabular text-[12.5px] text-muted">{{ t('factory_erp.incoming.defects_of', { defects: formatNumber(row.defects), sample: formatNumber(row.sample) }) }}</span>
                    <span class="text-[12.5px] text-muted">{{ day(row.inspected_on) }}</span>
                    <AppBadge v-if="row.voided_at" tone="neutral">{{ t('factory_erp.incoming.voided') }}</AppBadge>
                    <template v-else>
                        <AppBadge :tone="row.result === 'pass' ? 'ok' : 'bad'" dot>{{ t(`factory_erp.incoming.results.${row.result}`) }}</AppBadge>
                        <AppBadge :tone="decisionTone(row.decision)">{{ row.decision ? t(`factory_erp.incoming.decisions.${row.decision}`) : t('factory_erp.incoming.waiting') }}</AppBadge>
                    </template>
                </RouterLink>
            </li>
        </ul>
    </PageFrame>
</template>
