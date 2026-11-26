<script setup>
import { t } from '@/lib/i18n';
import { money, percent } from '../lib';

/**
 * A dealer's prices as a waterfall, one row per item: list price, trade
 * discount, dealer price, scheme discount, net price, retail price (MRP) and
 * the dealer's margin, with the price list each price comes from. On a
 * phone the table scrolls sideways; the item stays first.
 */
defineProps({
    rows: { type: Array, required: true },
    showList: Boolean,
});
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full text-[13.5px]">
            <thead class="bg-surface-2 text-[12.5px] text-muted">
                <tr>
                    <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.item') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.list_price') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.trade_discount') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.dealer_price') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.scheme_discount') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.net_price') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.retail_price') }}</th>
                    <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.margin') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr v-for="row in rows" :key="row.item_id">
                    <td class="px-4 py-2">
                        <span class="block font-medium">{{ row.item_name }}</span>
                        <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.sku }}</span>
                        <span v-if="showList" class="ms-1 text-[12px] text-muted">· <span dir="ltr">{{ row.price_list_number }}</span></span>
                    </td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.list_price_minor, row.currency) }}</td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.trade_discount_minor, row.currency) }}<span class="block text-[12px] text-muted">{{ percent(row.trade_discount_bp) }}</span></td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.dealer_price_minor, row.currency) }}</td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.scheme_discount_minor, row.currency) }}</td>
                    <td class="px-4 py-2 text-end font-medium tabular-nums">{{ money(row.net_price_minor, row.currency) }}</td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.retail_price_minor, row.currency) }}</td>
                    <td class="px-4 py-2 text-end tabular-nums">{{ money(row.margin_minor, row.currency) }}<span v-if="row.margin_bp !== null" class="block text-[12px] text-muted">{{ percent(row.margin_bp) }}</span></td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
