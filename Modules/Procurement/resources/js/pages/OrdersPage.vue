<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ShoppingCart } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatMoney } from '@/lib/format';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { day, ORDER_STATUSES, statusTone } from '../lib';

/** Purchase orders of the warehouses at the unit and below, newest first; filter by status. */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const list = useResource(() => procurement.list('orders', status.value ? { status: status.value } : {}));
watch(status, () => {
    router.replace({ query: status.value ? { status: status.value } : {} });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);
const money = (row) => formatMoney({ amount: row.total_minor, currency: row.currency_code });

const exported = computed(() => ({
    module: 'procurement',
    page: 'procurement.orders',
    columns: [
        { key: 'number', label: t('procurement.fields.number') },
        { key: 'order_date', label: t('procurement.fields.date'), type: 'date' },
        { key: 'supplier', label: t('procurement.fields.supplier') },
        { key: 'expected_date', label: t('procurement.fields.expected_date'), type: 'date' },
        { key: 'status', label: t('procurement.fields.status'), value: (row) => t(`procurement.status.${row.status}`) },
        { key: 'total_minor', label: t('procurement.fields.total'), type: 'money' },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="procurement.guide.orders" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.orders.title')" :description="t('procurement.orders.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: ShoppingCart, title: t('procurement.orders.empty'), text: t('procurement.orders.empty_text') }">
        <template #actions>
            <AppButton v-if="can('procurement.manage')" variant="primary" :icon="ShoppingCart" :to="{ name: 'procurement-order-new' }">{{ t('procurement.orders.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('procurement.fields.status')">
                    <option value="">{{ t('procurement.common.any_status') }}</option>
                    <option v-for="value in ORDER_STATUSES" :key="value" :value="value">{{ t(`procurement.status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'procurement-order', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.supplier ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></span>
                            <span class="block text-[12.5px] text-muted">{{ day(row.order_date) }}<template v-if="row.expected_date"> · {{ t('procurement.home.expected', { date: day(row.expected_date) }) }}</template></span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`procurement.status.${row.status}`) }}</AppBadge>
                        <span class="tabular w-32 text-end text-[14px] font-semibold">{{ money(row) }}</span>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
