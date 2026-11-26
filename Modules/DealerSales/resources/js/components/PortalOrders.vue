<script setup>
import { ref } from 'vue';
import { ChevronDown, ShoppingCart } from 'lucide-vue-next';
import { AppBadge, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalDealerSalesApi } from '../api';
import { money, orderTone, qty, returnTone } from '../lib';

/**
 * A dealer's own orders in the client's portal (B2B2C): the last 30 (not
 * drafts), each opened in place with its items, deliveries (and invoice
 * state) and returns. No staff names; the server picks the dealer from the
 * portal record alone.
 */
const props = defineProps({ record: { type: String, required: true } });
const list = useResource(() => portalDealerSalesApi.orders(props.record));
const opened = ref(null);
const detail = ref(null);

async function open(id) {
    if (opened.value === id) {
        opened.value = null;
        return;
    }
    opened.value = id;
    detail.value = null;
    try {
        detail.value = (await portalDealerSalesApi.order(props.record, id)).data;
    } catch (error) {
        toast.error(error.message);
        opened.value = null;
    }
}
</script>

<template>
    <section class="card mb-5">
        <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.portal.orders') }}</h2>
        <p v-if="list.loading.value && !list.data.value" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
        <p v-else-if="list.error.value" class="px-5 py-4 text-[13px] text-bad">{{ list.error.value.message }}</p>
        <div v-else-if="!(list.data.value?.data ?? []).length" class="px-5 py-6 text-center">
            <ShoppingCart class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
            <p class="text-[13.5px] text-muted">{{ t('dealer_sales.portal.no_orders') }}</p>
        </div>
        <ul v-else class="divide-y divide-line">
            <li v-for="row in list.data.value.data" :key="row.id">
                <button type="button" class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-start hover:bg-surface-2" :aria-expanded="opened === row.id" @click="open(row.id)">
                    <span class="min-w-0 flex-1 text-[13.5px]"><span class="font-mono font-medium" dir="ltr">{{ row.number }}</span> · {{ formatDate(row.order_on) }}</span>
                    <span class="text-[14px] font-medium tabular-nums">{{ money(row.total_minor, row.currency) }}</span>
                    <AppBadge :tone="orderTone(row.status)" dot>{{ t(`dealer_sales.order_status.${row.status}`) }}</AppBadge>
                    <ChevronDown class="size-4 text-muted transition-transform" :class="opened === row.id ? 'rotate-180' : ''" aria-hidden="true" />
                </button>
                <div v-if="opened === row.id" class="border-t border-line bg-surface-2 px-5 py-4 text-[13.5px]">
                    <p v-if="!detail" class="text-muted">{{ t('dealer_sales.common.loading') }}</p>
                    <template v-else>
                        <p v-if="detail.status_reason" class="mb-2">{{ t('dealer_sales.fields.reason') }}: {{ detail.status_reason }}</p>
                        <ul class="mb-3 space-y-1">
                            <li v-for="line in detail.lines" :key="line.id" class="flex flex-wrap gap-x-3">
                                <span class="flex-1">{{ line.item_name }}</span>
                                <span class="tabular-nums">{{ qty(line.quantity_milli) }} × {{ money(line.unit_price_minor, detail.currency) }}</span>
                                <span class="w-28 text-end font-medium tabular-nums">{{ money(line.amount_minor, detail.currency) }}</span>
                                <span v-if="line.delivered_milli" class="w-full text-[12px] text-muted">{{ t('dealer_sales.portal.got', { qty: qty(line.delivered_milli) }) }}</span>
                            </li>
                        </ul>
                        <p v-for="delivery in detail.deliveries" :key="delivery.id" class="text-[12.5px] text-muted">
                            {{ t('dealer_sales.portal.delivery', { number: delivery.number, day: formatDate(delivery.delivered_on), amount: money(delivery.value_minor, delivery.currency) }) }}
                            <template v-if="delivery.invoice?.due_date"> · {{ t('dealer_sales.portal.due', { day: formatDate(delivery.invoice.due_date) }) }}</template>
                        </p>
                        <p v-for="ret in detail.returns" :key="ret.id" class="mt-1 flex flex-wrap items-center gap-2 text-[12.5px]">
                            <span>{{ t(`dealer_sales.return_kinds.${ret.kind}`) }} <span class="font-mono" dir="ltr">{{ ret.number }}</span> · {{ money(ret.value_minor, ret.currency) }}</span>
                            <AppBadge :tone="returnTone(ret.status)">{{ t(`dealer_sales.return_status.${ret.status}`) }}</AppBadge>
                        </p>
                    </template>
                </div>
            </li>
        </ul>
    </section>
</template>
