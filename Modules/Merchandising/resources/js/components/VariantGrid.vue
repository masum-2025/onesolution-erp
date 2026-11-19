<script setup>
import { computed } from 'vue';
import { CountInput } from '@/ui';
import { t } from '@/lib/i18n';
import { variantsOf } from '../lib';

/**
 * Pieces per variant of a style (every combination of its attributes), one
 * row each, with the total. The model is variant key -> whole number.
 */
const props = defineProps({
    style: { type: Object, default: null },
    modelValue: { type: Object, required: true },
    error: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const rows = computed(() => variantsOf(props.style));
const total = computed(() => rows.value.reduce((sum, row) => sum + (Number(props.modelValue[row.key]) || 0), 0));
const set = (key, value) => emit('update:modelValue', { ...props.modelValue, [key]: value });
</script>

<template>
    <div>
        <p v-if="!style" class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted">{{ t('merchandising.grid.no_style') }}</p>
        <table v-else class="w-full text-[13.5px]">
            <thead>
                <tr class="text-start text-[12px] text-muted">
                    <th class="py-1.5 text-start font-medium">{{ t('merchandising.grid.variant') }}</th>
                    <th class="w-36 py-1.5 text-end font-medium">{{ t('merchandising.grid.pieces') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr v-for="row in rows" :key="row.key">
                    <td class="py-1.5" dir="auto">{{ row.label }}</td>
                    <td class="py-1.5"><CountInput :model-value="modelValue[row.key] ?? null" :min="0" :max="10000000" class="field-input tabular text-end" :aria-label="`${t('merchandising.grid.pieces')} ${row.label}`" @update:model-value="set(row.key, $event)" /></td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="font-semibold">
                    <td class="pt-2">{{ t('merchandising.grid.total') }}</td>
                    <td class="tabular pt-2 text-end">{{ total }}</td>
                </tr>
            </tfoot>
        </table>
        <p v-if="error" class="mt-2 text-[12.5px] text-bad" role="alert">{{ error }}</p>
    </div>
</template>
