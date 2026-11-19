<script setup>
import { computed, ref } from 'vue';
import { PackageCheck, ShoppingCart } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, PageFrame, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { planningApi } from '../api';
import { day, formatQuantity } from '../lib';

/**
 * Material shortages of the planned orders (MRP): per item what is short
 * after the store, purchase orders and requisitions; per order (in the order
 * they start) what it needs, what is covered and by when; a requisition for
 * one order's shortage when Purchasing is on.
 */
const pp = planningApi(currentOrganization().id);
const mayPlan = can('production_planning.plan');
const mrp = useResource(() => pp.mrp());
const data = computed(() => mrp.data.value?.data ?? null);
const view = ref('short');
const views = computed(() => [
    { value: 'short', label: t('production_planning.materials.only_short') },
    { value: 'all', label: t('production_planning.materials.all_orders') },
]);
const orders = computed(() => (data.value?.orders ?? []).filter((row) => view.value === 'all' || row.short));
const busy = ref('');

async function raise(row) {
    busy.value = row.order_id;
    try {
        const { data: requisition } = await pp.requisition(row.order_id);
        toast.success(t('production_planning.materials.raised', { number: requisition.number ?? '' }));
        mrp.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}

const exported = computed(() => ({
    module: 'production_planning',
    page: 'production_planning.materials',
    columns: [
        { key: 'item_sku', label: t('production_planning.fields.item') },
        { key: 'item_name', label: t('production_planning.fields.item_name') },
        { key: 'on_hand_milli', label: t('production_planning.fields.on_hand'), value: (row) => formatQuantity(row.on_hand_milli) },
        { key: 'ordered_milli', label: t('production_planning.fields.ordered'), value: (row) => formatQuantity(row.ordered_milli) },
        { key: 'requested_milli', label: t('production_planning.fields.requested'), value: (row) => formatQuantity(row.requested_milli) },
        { key: 'short_milli', label: t('production_planning.fields.short'), value: (row) => formatQuantity(row.short_milli) },
    ],
    rows: data.value?.items ?? [],
}));
</script>

<template>
    <PageFrame guide="production_planning.guide.materials" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="t('production_planning.materials.title')" :description="t('production_planning.materials.text', { from: day(mrp.data.value?.meta?.from), to: day(mrp.data.value?.meta?.to) })" width="xl" :export="exported" :resource="mrp"
               :empty="{ when: !(data?.orders ?? []).length, icon: PackageCheck, title: t('production_planning.materials.empty'), text: t('production_planning.materials.empty_text') }">
        <template #top>
            <p v-if="data && !data.procurement" class="mb-4 rounded-md bg-warn/10 px-4 py-3 text-[13px]">{{ t('production_planning.materials.procurement_off') }}</p>
        </template>

        <section class="card mb-5">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('production_planning.materials.items_title') }}</h2>
            <p v-if="!(data?.items ?? []).length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.materials.nothing_short') }}</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="text-muted">
                        <tr>
                            <th class="px-5 py-2 text-start font-medium">{{ t('production_planning.fields.item') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.on_hand') }}</th>
                            <th v-if="data.procurement" class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.ordered') }}</th>
                            <th v-if="data.procurement" class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.requested') }}</th>
                            <th class="px-5 py-2 text-end font-medium">{{ t('production_planning.fields.short') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="item in data.items" :key="item.item_id">
                            <td class="px-5 py-2"><span class="font-mono" dir="ltr">{{ item.item_sku }}</span> · {{ item.item_name }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatQuantity(item.on_hand_milli) }}</td>
                            <td v-if="data.procurement" class="tabular px-3 py-2 text-end">{{ formatQuantity(item.ordered_milli) }}</td>
                            <td v-if="data.procurement" class="tabular px-3 py-2 text-end">{{ formatQuantity(item.requested_milli) }}</td>
                            <td class="tabular px-5 py-2 text-end font-semibold text-bad">{{ formatQuantity(item.short_milli) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="mb-3 print:hidden">
            <AppSegmented v-model="view" :options="views" :label="t('production_planning.materials.orders_title')" />
        </div>
        <p v-if="!orders.length" class="card px-5 py-4 text-[13px] text-muted">{{ t('production_planning.materials.no_short_orders') }}</p>
        <section v-for="row in orders" :key="row.order_id" class="card mb-4">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-5 py-3">
                <span class="min-w-0 flex-1">
                    <span class="block text-[14px] font-semibold">{{ row.order_number }} · {{ row.style_code }}</span>
                    <span class="block text-[12.5px] text-muted">
                        {{ t('production_planning.materials.starts', { date: day(row.first_start) }) }} · {{ t('production_planning.materials.needed_by', { date: day(row.needed_by) }) }}
                    </span>
                </span>
                <AppBadge v-if="row.overdue" tone="bad" dot>{{ t('production_planning.materials.overdue') }}</AppBadge>
                <AppBadge v-else-if="row.short" tone="warn" dot>{{ t('production_planning.materials.short') }}</AppBadge>
                <AppBadge v-else tone="ok" dot>{{ t('production_planning.materials.covered') }}</AppBadge>
                <AppBadge v-if="row.requisition" tone="brand">{{ t('production_planning.materials.requisition', { number: row.requisition.number ?? '', status: t(`production_planning.requisition_status.${row.requisition.status}`) }) }}</AppBadge>
                <AppButton v-else-if="mayPlan && data.procurement && row.short" variant="secondary" size="sm" :icon="ShoppingCart" :loading="busy === row.order_id" @click="raise(row)">
                    {{ t('production_planning.materials.raise') }}
                </AppButton>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="text-muted">
                        <tr>
                            <th class="px-5 py-2 text-start font-medium">{{ t('production_planning.fields.item') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.need') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.issued') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.covered') }}</th>
                            <th class="px-5 py-2 text-end font-medium">{{ t('production_planning.fields.short') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="line in row.lines" :key="line.item_id">
                            <td class="px-5 py-2"><span class="font-mono" dir="ltr">{{ line.item_sku }}</span> · {{ line.item_name }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatQuantity(line.need_milli) }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatQuantity(line.issued_milli) }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatQuantity(line.covered_milli) }}</td>
                            <td class="tabular px-5 py-2 text-end" :class="line.short_milli > 0 ? 'font-semibold text-bad' : 'text-muted'">{{ formatQuantity(line.short_milli) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </PageFrame>
</template>
