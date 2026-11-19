<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Scale } from 'lucide-vue-next';
import { AppBadge, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { formatQuantity, money } from '../lib';

/**
 * Costing against actual for one factory order: the style's approved cost
 * sheet for the order's pieces beside the materials really given to the
 * floor so far, item by item, and the standard minutes earned by the good
 * pieces. Money compares only in the same currency (no rate is guessed).
 */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const orders = useResource(() => dev.orders());
const orderRows = computed(() => orders.data.value?.data ?? []);
const orderId = ref(route.query.order ?? '');
const result = useResource(() => (orderId.value ? dev.costing(orderId.value) : Promise.resolve({ data: null })));
watch(orderId, (value) => {
    router.replace({ query: value ? { order: value } : {} });
    result.reload();
});
const costing = computed(() => result.data.value?.data ?? null);
const actualMoney = (amount) => money(amount, costing.value?.actual_currency);
const plannedMoney = (amount) => money(amount, costing.value?.sheet?.currency_code);
const tone = (variance) => (variance > 0 ? 'bad' : (variance < 0 ? 'ok' : 'neutral'));

const exported = computed(() => (costing.value ? {
    module: 'product_dev',
    page: 'product_dev.costing',
    subtitle: [costing.value.order.number, `${costing.value.sheet.number} / ${costing.value.sheet.revision}`].join(' · '),
    columns: [
        { key: 'item', label: t('product_dev.costing.item'), value: (row) => [row.item_sku, row.item_name].filter(Boolean).join(' · ') },
        { key: 'planned_milli', label: t('product_dev.costing.planned_qty'), value: (row) => formatQuantity(row.planned_milli) },
        { key: 'actual_milli', label: t('product_dev.costing.actual_qty'), value: (row) => formatQuantity(row.actual_milli) },
        { key: 'variance_milli', label: t('product_dev.costing.variance'), value: (row) => formatQuantity(row.variance_milli) },
        { key: 'planned_minor', label: t('product_dev.costing.planned_cost'), value: (row) => plannedMoney(row.planned_minor) },
        { key: 'actual_minor', label: t('product_dev.costing.actual_cost'), value: (row) => actualMoney(row.actual_minor) },
    ],
    rows: costing.value.materials,
} : null));
</script>

<template>
    <PageFrame guide="product_dev.guide.costing" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.costing.title')" :description="t('product_dev.costing.text')" width="xl" :export="exported" :resource="orders"
               :empty="{ when: !orderRows.length, icon: Scale, title: t('product_dev.costing.no_orders'), text: t('product_dev.costing.no_orders_text') }">
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="orderId" class="field-input w-full sm:w-96" :aria-label="t('product_dev.costing.order')">
                    <option value="">{{ t('product_dev.costing.choose_order') }}</option>
                    <option v-for="order in orderRows" :key="order.id" :value="order.id">{{ order.number }} · {{ order.style_code }} · {{ t('product_dev.samples.pieces', { count: order.pieces }) }}</option>
                </select>
            </div>
        </template>

        <p v-if="!orderId" class="card px-5 py-6 text-[13px] text-muted">{{ t('product_dev.costing.pick') }}</p>
        <p v-else-if="result.loading.value" class="card px-5 py-6 text-[13px] text-muted">{{ t('product_dev.common.loading') }}</p>
        <p v-else-if="result.error.value" class="card px-5 py-6 text-[13px] text-bad" role="alert">{{ result.error.value.message }}</p>
        <template v-else-if="costing">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.sheet') }}</p>
                    <RouterLink :to="{ name: 'product-dev-cost-sheet', params: { id: costing.sheet.id } }" class="font-mono text-[14px] text-brand-text hover:underline" dir="ltr">{{ costing.sheet.number }} / {{ costing.sheet.revision }}</RouterLink>
                </div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.pieces') }}</p><p class="tabular text-[14px] font-medium">{{ costing.order.pieces }} · {{ t('product_dev.costing.good', { count: costing.good_pieces }) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.cost_price') }}</p><p class="tabular text-[14px] font-medium">{{ plannedMoney(costing.sheet.piece_price_minor) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.order_price') }}</p>
                    <p class="tabular text-[14px] font-medium">{{ money(costing.order.unit_price_minor, costing.order.currency) }}
                        <AppBadge v-if="costing.price_gap_minor !== null" :tone="costing.price_gap_minor < 0 ? 'bad' : 'ok'" class="ms-1">{{ money(costing.price_gap_minor, costing.order.currency) }}</AppBadge>
                    </p>
                </div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.planned_material') }}</p><p class="tabular text-[14px] font-medium">{{ plannedMoney(costing.planned_material_minor) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.actual_material') }}</p><p class="tabular text-[14px] font-medium">{{ actualMoney(costing.actual_material_minor) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.variance') }}</p>
                    <AppBadge v-if="costing.comparable" :tone="tone(costing.material_variance_minor)">{{ actualMoney(costing.material_variance_minor) }}</AppBadge>
                    <p v-else class="text-[12.5px] text-muted">{{ t('product_dev.costing.not_comparable') }}</p>
                </div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.costing.minutes') }}</p><p class="tabular text-[14px]">{{ formatQuantity(costing.earned_minutes_milli) }} / {{ formatQuantity(costing.planned_minutes_milli) }}</p></div>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('product_dev.costing.materials') }}</h2>
                <p v-if="!costing.materials.length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.costing.no_materials') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full min-w-[720px] text-[13px]">
                        <thead>
                            <tr class="text-[12px] text-muted">
                                <th class="px-5 py-2 text-start font-medium">{{ t('product_dev.costing.item') }}</th>
                                <th class="py-2 text-end font-medium">{{ t('product_dev.costing.planned_qty') }}</th>
                                <th class="py-2 text-end font-medium">{{ t('product_dev.costing.actual_qty') }}</th>
                                <th class="py-2 text-end font-medium">{{ t('product_dev.costing.variance') }}</th>
                                <th class="py-2 text-end font-medium">{{ t('product_dev.costing.planned_cost') }}</th>
                                <th class="px-5 py-2 text-end font-medium">{{ t('product_dev.costing.actual_cost') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="row in costing.materials" :key="row.item_id">
                                <td class="px-5 py-2"><span class="font-mono" dir="ltr">{{ row.item_sku }}</span> · {{ row.item_name }}</td>
                                <td class="tabular py-2 text-end">{{ formatQuantity(row.planned_milli) }}</td>
                                <td class="tabular py-2 text-end">{{ formatQuantity(row.actual_milli) }}</td>
                                <td class="py-2 text-end"><AppBadge :tone="tone(row.variance_milli)">{{ formatQuantity(row.variance_milli) }}</AppBadge></td>
                                <td class="tabular py-2 text-end">{{ plannedMoney(row.planned_minor) }}</td>
                                <td class="tabular px-5 py-2 text-end">{{ actualMoney(row.actual_minor) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="border-t border-line px-5 py-3 text-[12px] text-muted">{{ t('product_dev.costing.hint') }}</p>
            </section>
        </template>
    </PageFrame>
</template>
