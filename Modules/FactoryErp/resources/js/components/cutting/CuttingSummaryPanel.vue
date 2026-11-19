<script setup>
import { computed } from 'vue';
import { AlertTriangle, CheckCircle2, Ruler } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../../api';
import { useFactorySetup } from '../../setup';
import { bpToPercent, formatMilli } from '../../lib';

/**
 * The order's cutting in numbers. Per variant: ordered, the most that may be
 * cut, cut, left, cut again. Per marker material: what the marker lays
 * should have used, what they used, what the bill of materials allows for
 * those pieces and what the store gave; above the company's warning line it
 * says so in words and with an icon, not by colour alone.
 */
const props = defineProps({
    order: { type: Object, required: true },
});
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const summary = useResource(() => api.cuttingSummary(props.order.id));
const variants = computed(() => summary.data.value?.data?.variants ?? []);
const materials = computed(() => summary.data.value?.data?.materials ?? []);
const unit = (row) => setup.unitCode(row.item_id);
</script>

<template>
    <div class="space-y-5">
        <section class="card">
            <header class="border-b border-line px-5 py-3">
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.summary.variants') }}</h2>
            </header>
            <SkeletonRows v-if="summary.loading.value && !summary.data.value" :rows="3" />
            <ErrorState v-else-if="summary.error.value" compact :error="summary.error.value" @retry="summary.reload()" />
            <div v-else class="overflow-x-auto p-3 sm:p-4">
                <table class="w-full min-w-max text-[13px]">
                    <thead>
                        <tr class="text-[12px] text-muted">
                            <th scope="col" class="px-2 py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                            <th v-for="col in ['ordered', 'allowed', 'cut', 'left', 'recut']" :key="col" scope="col" class="px-2 py-1.5 text-end font-medium">{{ t(`factory_erp.summary.cols.${col}`) }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="row in variants" :key="row.variant_key">
                            <th scope="row" class="px-2 py-1.5 text-start font-medium text-fg">{{ row.label || t('factory_erp.sheet.pieces') }}</th>
                            <td class="tabular px-2 py-1.5 text-end">{{ formatNumber(row.ordered) }}</td>
                            <td class="tabular px-2 py-1.5 text-end text-muted">{{ formatNumber(row.allowed) }}</td>
                            <td class="tabular px-2 py-1.5 text-end font-semibold">{{ formatNumber(row.cut) }}</td>
                            <td class="tabular px-2 py-1.5 text-end" :class="row.left ? 'text-fg' : 'text-ok'">{{ formatNumber(row.left) }}</td>
                            <td class="tabular px-2 py-1.5 text-end text-muted">{{ formatNumber(row.recut) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card">
            <header class="border-b border-line px-5 py-3">
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.summary.materials') }}</h2>
                <p class="text-[12.5px] text-muted">{{ t('factory_erp.summary.materials_text', { percent: bpToPercent(setup.rules.value.fabric_variance_warn_bp ?? 0) }) }}</p>
            </header>
            <SkeletonRows v-if="summary.loading.value && !summary.data.value" :rows="2" />
            <EmptyState v-else-if="!summary.error.value && !materials.length" compact :icon="Ruler" :title="t('factory_erp.summary.no_materials')" :text="t('factory_erp.summary.no_materials_text')" />
            <ul v-else-if="!summary.error.value" class="divide-y divide-line">
                <li v-for="row in materials" :key="row.item_id" class="px-5 py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="min-w-0 flex-1 text-[13.5px] font-medium text-fg">{{ setup.itemName(row.item_id) }}</p>
                        <AppBadge v-if="row.over" tone="bad"><AlertTriangle class="me-1 inline size-3.5" aria-hidden="true" />{{ t('factory_erp.summary.over', { percent: bpToPercent(row.variance_bp) }) }}</AppBadge>
                        <AppBadge v-else-if="row.variance_bp !== null" tone="ok"><CheckCircle2 class="me-1 inline size-3.5" aria-hidden="true" />{{ t('factory_erp.summary.within', { percent: bpToPercent(row.variance_bp) }) }}</AppBadge>
                    </div>
                    <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-[12.5px] sm:grid-cols-5">
                        <div><dt class="text-muted">{{ t('factory_erp.summary.cols.planned') }}</dt><dd class="tabular font-medium">{{ formatMilli(row.planned_milli) }} {{ unit(row) }}</dd></div>
                        <div><dt class="text-muted">{{ t('factory_erp.summary.cols.used') }}</dt><dd class="tabular font-medium">{{ formatMilli(row.used_milli) }} {{ unit(row) }}</dd></div>
                        <div><dt class="text-muted">{{ t('factory_erp.summary.cols.bom') }}</dt><dd class="tabular font-medium">{{ formatMilli(row.bom_milli) }} {{ unit(row) }}</dd></div>
                        <div><dt class="text-muted">{{ t('factory_erp.summary.cols.issued') }}</dt><dd class="tabular font-medium">{{ formatMilli(row.issued_milli) }} {{ unit(row) }}</dd></div>
                        <div><dt class="text-muted">{{ t('factory_erp.summary.cols.per_piece') }}</dt><dd class="tabular font-medium">{{ row.per_piece_milli === null ? '—' : `${formatMilli(row.per_piece_milli)} ${unit(row)}` }}</dd></div>
                    </dl>
                    <p class="mt-1 text-[12px] text-muted">
                        {{ t('factory_erp.summary.lays', { lays: formatNumber(row.lays), plies: formatNumber(row.plies), pieces: formatNumber(row.pieces) }) }}
                        <template v-if="row.unrecorded_lays"> · {{ t('factory_erp.summary.unrecorded', { lays: formatNumber(row.unrecorded_lays) }) }}</template>
                    </p>
                </li>
            </ul>
        </section>
    </div>
</template>
