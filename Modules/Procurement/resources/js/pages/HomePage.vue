<script setup>
import { computed } from 'vue';
import { AlarmClock, ClipboardList, FilePlus2, PackageOpen, ShoppingCart } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { day, formatQuantity, statusTone } from '../lib';

/**
 * Purchasing at a glance for the unit and below: approved requisition lines
 * still to order, orders with goods still to come, and the late ones first.
 */
const procurement = procurementApi(currentOrganization().id);
const pending = useResource(() => procurement.pending());
const data = computed(() => pending.data.value?.data ?? { to_order: [], to_receive: [], late: [] });
const late = computed(() => data.value.to_receive.filter((row) => row.late));
const nothing = computed(() => !data.value.to_order.length && !data.value.to_receive.length);
</script>

<template>
    <PageFrame guide="procurement.guide.home" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.home.title')" :description="t('procurement.home.text')" width="xl" :resource="pending"
               :empty="{ when: nothing, icon: ShoppingCart, title: t('procurement.home.empty'), text: t('procurement.home.empty_text') }">
        <template #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton v-if="can('procurement.request') || can('procurement.manage')" variant="primary" :icon="FilePlus2" :to="{ name: 'procurement-requisition-new' }">{{ t('procurement.requisitions.new') }}</AppButton>
                <AppButton v-if="can('procurement.manage')" variant="secondary" :icon="ShoppingCart" :to="{ name: 'procurement-order-new' }">{{ t('procurement.orders.new') }}</AppButton>
            </div>
        </template>

        <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="card p-5">
                <p class="flex items-center gap-2 text-[13px] text-muted"><ClipboardList class="size-4" aria-hidden="true" />{{ t('procurement.home.to_order') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ data.to_order.length }}</p>
            </div>
            <div class="card p-5">
                <p class="flex items-center gap-2 text-[13px] text-muted"><PackageOpen class="size-4" aria-hidden="true" />{{ t('procurement.home.to_receive') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold">{{ data.to_receive.length }}</p>
            </div>
            <div class="card p-5" :class="late.length ? 'ring-1 ring-warn' : ''">
                <p class="flex items-center gap-2 text-[13px] text-muted"><AlarmClock class="size-4" aria-hidden="true" />{{ t('procurement.home.late') }}</p>
                <p class="tabular mt-1 text-[26px] font-semibold" :class="late.length ? 'text-warn' : ''">{{ late.length }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.home.to_receive') }}</h2>
                <p v-if="!data.to_receive.length" class="px-5 py-4 text-[13px] text-muted">{{ t('procurement.home.none_to_receive') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in [...late, ...data.to_receive.filter((r) => !r.late)]" :key="row.order_id">
                        <RouterLink :to="{ name: 'procurement-order', params: { id: row.order_id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ row.supplier ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></span>
                                <span class="block text-[12.5px] text-muted">{{ t('procurement.home.expected', { date: day(row.expected_date) }) }}</span>
                            </span>
                            <AppBadge v-if="row.late" tone="warn" dot>{{ t('procurement.home.late_badge') }}</AppBadge>
                            <AppBadge v-else :tone="statusTone(row.status)" dot>{{ t(`procurement.status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.home.to_order') }}</h2>
                <p v-if="!data.to_order.length" class="px-5 py-4 text-[13px] text-muted">{{ t('procurement.home.none_to_order') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in data.to_order" :key="row.requisition_line_id">
                        <RouterLink :to="{ name: 'procurement-requisition', params: { id: row.requisition_id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ row.item ?? '—' }}</span>
                                <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('procurement.home.needed_by', { date: day(row.needed_by) }) }}</span>
                            </span>
                            <span class="tabular text-[14px] font-semibold">{{ formatQuantity(row.open_milli) }}</span>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
