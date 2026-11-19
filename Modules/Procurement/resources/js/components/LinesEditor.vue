<script setup>
import { Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, MoneyInput } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, unitNameOf } from '../lib';

/**
 * Lines of a requisition, request for quotation or purchase order: an item
 * (stock items from the lookups), a quantity typed as text, and a price for
 * one when asked (required on orders, an estimate on requisitions).
 */
const props = defineProps({
    lines: { type: Array, required: true },
    lookups: { type: Object, default: null },
    price: { type: String, default: '' }, // '' | 'estimate' | 'required'
    currency: { type: String, default: null },
    errors: { type: Object, default: () => ({}) },
});

const blank = () => ({ item_id: '', quantity: '', unit_price_minor: null, requisition_line_id: null, note: '' });

function remove(index) {
    if (props.lines.length > 1) props.lines.splice(index, 1);
    else Object.assign(props.lines[index], blank());
}
</script>

<template>
    <section class="card mb-5">
        <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.lines.title') }}</h2>
        <p v-if="errors.lines" class="px-5 pt-3 text-[12.5px] text-bad" role="alert">{{ errors.lines[0] }}</p>
        <ul class="divide-y divide-line">
            <li v-for="(line, index) in lines" :key="index" class="grid grid-cols-1 gap-2 px-5 py-3" :class="price ? 'sm:grid-cols-[minmax(0,1fr)_8rem_10rem_auto]' : 'sm:grid-cols-[minmax(0,1fr)_8rem_auto]'">
                <div class="min-w-0">
                    <select v-model="line.item_id" class="field-input" :aria-label="t('procurement.lines.item')">
                        <option value="">{{ t('procurement.lines.choose_item') }}</option>
                        <option v-for="item in lookups?.items ?? []" :key="item.id" :value="item.id">{{ item.name }} · {{ item.sku }}</option>
                    </select>
                    <p v-if="firstError(errors, `lines.${index}`, `lines.${index}.item_id`, `lines.${index}.quantity_milli`, `lines.${index}.unit_price_minor`, `lines.${index}.requisition_line_id`)" class="mt-1 text-[12px] text-bad" role="alert">
                        {{ firstError(errors, `lines.${index}`, `lines.${index}.item_id`, `lines.${index}.quantity_milli`, `lines.${index}.unit_price_minor`, `lines.${index}.requisition_line_id`) }}
                    </p>
                </div>
                <label class="grid gap-0.5 text-[11.5px] text-muted">
                    {{ t('procurement.lines.quantity') }}{{ unitNameOf(lookups, line.item_id) ? ` (${unitNameOf(lookups, line.item_id)})` : '' }}
                    <input v-model="line.quantity" inputmode="decimal" class="field-input tabular text-end text-[14px] text-fg" dir="ltr" placeholder="0" />
                </label>
                <label v-if="price" class="grid gap-0.5 text-[11.5px] text-muted">
                    {{ t(price === 'required' ? 'procurement.lines.unit_price' : 'procurement.lines.estimate') }}
                    <MoneyInput v-model="line.unit_price_minor" :currency="currency" />
                </label>
                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" class="sm:mt-5" :aria-label="t('procurement.lines.remove')" @click="remove(index)" />
            </li>
        </ul>
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-5 py-3">
            <AppButton size="sm" variant="ghost" :icon="Plus" @click="lines.push(blank())">{{ t('procurement.lines.add') }}</AppButton>
            <slot name="footer" />
        </div>
    </section>
</template>
