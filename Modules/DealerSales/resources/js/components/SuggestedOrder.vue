<script setup>
import { computed } from 'vue';
import { ShoppingCart, Sparkles } from 'lucide-vue-next';
import { AppButton } from '@/ui';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { money, qty } from '../lib';

/**
 * What a dealer should order to hold its stock norm days: per item what it
 * sold (or took from us, until secondary sales come in) over the last days,
 * per day, its stock when known, the target and the suggested quantity at
 * its price today. "Make order" opens the order dialog with these lines.
 */
const props = defineProps({
    data: { type: Object, default: null },
    mayOrder: Boolean,
});
const emit = defineEmits(['order']);
const lines = computed(() => props.data?.lines ?? []);
const stockKnown = computed(() => lines.value.some((line) => line.stock_milli !== null));
</script>

<template>
    <section class="card">
        <div class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
            <span class="min-w-0 flex-1">
                <span class="block text-[14.5px] font-semibold">{{ t('dealer_sales.suggested.title') }}</span>
                <span v-if="data" class="block text-[12.5px] text-muted">{{ t(`dealer_sales.suggested.basis_${data.basis}`, { days: data.stock_norm_days, lookback: data.lookback_days, from: formatDate(data.from), to: formatDate(data.to) }) }}</span>
            </span>
            <AppButton v-if="mayOrder && lines.length" variant="primary" :icon="ShoppingCart" @click="emit('order', lines)">{{ t('dealer_sales.suggested.make_order') }}</AppButton>
        </div>
        <div v-if="!lines.length" class="px-5 py-6 text-center">
            <Sparkles class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
            <p class="text-[14px] font-medium">{{ t('dealer_sales.suggested.none') }}</p>
            <p class="text-[13px] text-muted">{{ t('dealer_sales.suggested.none_text') }}</p>
        </div>
        <div v-else class="overflow-x-auto">
            <table class="w-full text-[13.5px]">
                <thead class="bg-surface-2 text-[12.5px] text-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.fields.item') }}</th>
                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.suggested.offtake') }}</th>
                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.suggested.daily') }}</th>
                        <th v-if="stockKnown" scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.suggested.stock') }}</th>
                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.suggested.target') }}</th>
                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.suggested.suggested') }}</th>
                        <th scope="col" class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.fields.amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="line in lines" :key="line.item_id">
                        <td class="px-4 py-2"><span class="block font-medium">{{ line.item_name }}</span><span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span></td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ qty(line.offtake_milli) }}</td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ qty(line.daily_milli) }}</td>
                        <td v-if="stockKnown" class="px-4 py-2 text-end tabular-nums">{{ qty(line.stock_milli) }}</td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ qty(line.target_milli) }}</td>
                        <td class="px-4 py-2 text-end font-semibold tabular-nums">{{ qty(line.suggested_milli) }}</td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ line.amount_minor === null ? t('dealer_sales.order.no_price') : money(line.amount_minor, data.currency) }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="border-t border-line font-semibold">
                        <td :colspan="stockKnown ? 6 : 5" class="px-4 py-2 text-end">{{ t('dealer_sales.fields.total') }}</td>
                        <td class="px-4 py-2 text-end tabular-nums">{{ money(data.total_minor, data.currency) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
</template>
