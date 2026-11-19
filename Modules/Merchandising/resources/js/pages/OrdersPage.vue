<script setup>
import { computed, ref, watch } from 'vue';
import { Factory } from 'lucide-vue-next';
import { AppBadge, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import { day, money, ORDER_STATUSES, statusTone } from '../lib';

/**
 * Buyers' orders (the factory's) of the unit and below with their TNA at a
 * glance: how many milestones are late, due soon and done.
 */
const merchandising = merchandisingApi(currentOrganization().id);
const status = ref('');
const list = useResource(() => merchandising.orders(status.value ? { status: status.value } : {}));
watch(status, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);

const exported = computed(() => ({
    module: 'merchandising',
    page: 'merchandising.orders',
    columns: [
        { key: 'number', label: t('merchandising.fields.number') },
        { key: 'buyer', label: t('merchandising.fields.buyer') },
        { key: 'style_code', label: t('merchandising.fields.style') },
        { key: 'po_number', label: t('merchandising.fields.po_number') },
        { key: 'pieces', label: t('merchandising.fields.quantity') },
        { key: 'value_minor', label: t('merchandising.fields.total'), value: (row) => money(row.value_minor, row.currency) },
        { key: 'ship_on', label: t('merchandising.fields.ship_on'), type: 'date' },
        { key: 'late', label: t('merchandising.state.late'), value: (row) => row.tna?.late ?? '' },
        { key: 'status', label: t('merchandising.fields.status'), value: (row) => t(`merchandising.order_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="merchandising.guide.orders" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }" :title="t('merchandising.orders.title')" :description="t('merchandising.orders.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Factory, title: t('merchandising.orders.empty'), text: t('merchandising.orders.empty_text') }">
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('merchandising.fields.status')">
                    <option value="">{{ t('merchandising.common.any_status') }}</option>
                    <option v-for="value in ORDER_STATUSES" :key="value" :value="value">{{ t(`merchandising.order_status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'merchandising-order', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.buyer ?? '—' }} · {{ row.style_code }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></span>
                            <span class="block text-[12.5px] text-muted">{{ t('merchandising.inquiries.pieces', { count: row.pieces }) }} · {{ money(row.value_minor, row.currency) }} · {{ t('merchandising.inquiries.ship', { date: day(row.ship_on) }) }}</span>
                        </span>
                        <span v-if="row.tna" class="flex flex-wrap gap-1.5">
                            <AppBadge v-if="row.tna.late" tone="bad" dot>{{ t('merchandising.orders.late', { count: row.tna.late }) }}</AppBadge>
                            <AppBadge v-if="row.tna.due" tone="warn" dot>{{ t('merchandising.orders.due', { count: row.tna.due }) }}</AppBadge>
                            <AppBadge tone="ok">{{ t('merchandising.orders.done', { done: row.tna.done, all: row.tna.done + row.tna.late + row.tna.due + row.tna.waiting }) }}</AppBadge>
                        </span>
                        <AppBadge v-else tone="neutral">{{ t('merchandising.orders.no_tna') }}</AppBadge>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`merchandising.order_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
