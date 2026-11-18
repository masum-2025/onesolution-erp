<script setup>
import { computed } from 'vue';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { piecesOf, sheetTotals, variantLayout } from '../lib';

/**
 * An order sheet for any product: the first attribute across (sizes), the
 * others combined down the rows (colours; "Matt / 180"), pieces in each
 * cell, totals per column, per row and in all. A product without
 * attributes has one cell. Read-only when the order cannot change.
 * v-model is {variantKey: text typed}; numbers are checked by the page.
 */
const props = defineProps({
    axes: { type: Array, required: true },
    names: { type: Object, default: () => ({}) },
    modelValue: { type: Object, required: true },
    readonly: Boolean,
});
const emit = defineEmits(['update:modelValue']);
const layout = computed(() => variantLayout(props.axes));
const name = (code) => props.names[code] || code;
const corner = computed(() => props.axes.slice(1).map((axis) => name(axis.code)).join(' / '));
const across = computed(() => (props.axes.length ? name(props.axes[0].code) : ''));
const cells = computed(() => Object.fromEntries(Object.entries(props.modelValue).map(([key, text]) => [key, piecesOf(text) ?? 0])));
const bad = (key) => piecesOf(props.modelValue[key] ?? '') === null;
const totals = computed(() => sheetTotals(props.axes, cells.value));
const set = (key, value) => emit('update:modelValue', { ...props.modelValue, [key]: value });
const cellName = (column, row) => [column, row.label].filter(Boolean).join(' / ') || t('factory_erp.sheet.pieces');
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full min-w-max text-[13px]">
            <thead>
                <tr class="text-[12px] text-muted">
                    <th scope="col" class="px-2 py-2 text-start font-medium">{{ corner }}<span v-if="corner && across"> · </span>{{ across }}</th>
                    <th v-for="column in layout.columns" :key="column" scope="col" class="px-2 py-2 text-center font-semibold text-fg-2">{{ column || t('factory_erp.sheet.pieces') }}</th>
                    <th v-if="layout.columns.length > 1" scope="col" class="px-2 py-2 text-end font-medium">{{ t('factory_erp.sheet.total') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr v-for="row in layout.rows" :key="row.id">
                    <th scope="row" class="whitespace-nowrap px-2 py-1.5 text-start font-medium text-fg">{{ row.label }}</th>
                    <td v-for="column in layout.columns" :key="column" class="px-1 py-1">
                        <span v-if="readonly" class="tabular block text-center">{{ cells[layout.key(column, row)] ? formatNumber(cells[layout.key(column, row)]) : '·' }}</span>
                        <input
                            v-else
                            :value="modelValue[layout.key(column, row)] ?? ''"
                            inputmode="numeric"
                            class="field-input tabular w-20 text-center"
                            :class="bad(layout.key(column, row)) ? 'border-bad' : ''"
                            :aria-invalid="bad(layout.key(column, row))"
                            :aria-label="t('factory_erp.sheet.cell_of', { cell: cellName(column, row) })"
                            @input="set(layout.key(column, row), $event.target.value)"
                        />
                    </td>
                    <td v-if="layout.columns.length > 1" class="tabular px-2 py-1.5 text-end font-semibold">{{ formatNumber(totals.byRow[row.id]) }}</td>
                </tr>
            </tbody>
            <tfoot v-if="layout.rows.length > 1">
                <tr class="border-t-2 border-line">
                    <th scope="row" class="px-2 py-2 text-start text-[12px] font-medium text-muted">{{ t('factory_erp.sheet.total') }}</th>
                    <td v-for="column in layout.columns" :key="column" class="tabular px-2 py-2 text-center font-semibold">{{ formatNumber(totals.byColumn[column]) }}</td>
                    <td v-if="layout.columns.length > 1" class="tabular px-2 py-2 text-end text-[15px] font-bold text-fg">{{ formatNumber(totals.total) }}</td>
                </tr>
            </tfoot>
        </table>
        <p v-if="layout.rows.length === 1 && layout.columns.length > 1" class="mt-1 text-end text-[13px] font-semibold">{{ t('factory_erp.sheet.total') }} {{ formatNumber(totals.total) }}</p>
    </div>
</template>
