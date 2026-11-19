<script setup>
import { computed } from 'vue';
import { Plus, Trash2 } from 'lucide-vue-next';
import { AppButton } from '@/ui';
import { cleanNumber } from '@/lib/numbers';
import { t } from '@/lib/i18n';

/**
 * A tech pack's measurement sheet: the unit, and per point a code, a name,
 * the tolerance and a value per size (the style's first attribute). Read
 * only unless editable. The model is { unit, points: [{ code, name, tolerance, values }] }.
 */
const props = defineProps({
    modelValue: { type: Object, default: null },
    sizes: { type: Array, default: () => [] },
    editable: Boolean,
    error: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const sheet = computed(() => props.modelValue ?? { unit: 'cm', points: [] });
const columns = computed(() => {
    const seen = new Set(props.sizes);
    for (const point of sheet.value.points) Object.keys(point.values ?? {}).forEach((size) => seen.add(size));
    return [...seen];
});

const update = (change) => emit('update:modelValue', { ...sheet.value, ...change });
const setPoint = (index, change) => update({ points: sheet.value.points.map((point, at) => (at === index ? { ...point, ...change } : point)) });
const number = (text) => {
    const clean = cleanNumber(text);
    return clean === '' || !/^\d+(\.\d+)?$/.test(clean) ? null : Number(clean);
};
const addPoint = () => update({ points: [...sheet.value.points, { code: String.fromCharCode(65 + (sheet.value.points.length % 26)), name: '', tolerance: null, values: {} }] });
const removePoint = (index) => update({ points: sheet.value.points.filter((_, at) => at !== index) });
</script>

<template>
    <div>
        <div v-if="editable" class="mb-3 flex flex-wrap items-center gap-2">
            <label class="text-[13px] text-muted" for="spec-unit">{{ t('product_dev.tech_pack.unit') }}</label>
            <select id="spec-unit" class="field-input w-auto" :value="sheet.unit" @change="update({ unit: $event.target.value })">
                <option v-for="unit in ['cm', 'mm', 'inch']" :key="unit" :value="unit">{{ t(`product_dev.tech_pack.units.${unit}`) }}</option>
            </select>
        </div>
        <p v-if="!sheet.points.length && !editable" class="text-[13px] text-muted">{{ t('product_dev.tech_pack.no_points') }}</p>
        <div v-if="sheet.points.length" class="overflow-x-auto">
            <table class="w-full min-w-[520px] text-[13px]">
                <thead>
                    <tr class="text-[12px] text-muted">
                        <th class="w-16 py-1.5 text-start font-medium">{{ t('product_dev.tech_pack.point') }}</th>
                        <th class="py-1.5 text-start font-medium">{{ t('product_dev.tech_pack.point_name') }}</th>
                        <th v-for="size in columns" :key="size" class="w-20 py-1.5 text-end font-medium">{{ size }}</th>
                        <th class="w-20 py-1.5 text-end font-medium">± {{ t(`product_dev.tech_pack.units.${sheet.unit}`) }}</th>
                        <th v-if="editable" class="w-10"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="(point, index) in sheet.points" :key="index">
                        <td class="py-1.5 pe-2">
                            <input v-if="editable" class="field-input font-mono" maxlength="20" dir="ltr" :value="point.code" :aria-label="t('product_dev.tech_pack.point')" @input="setPoint(index, { code: $event.target.value.trim() })" />
                            <span v-else class="font-mono" dir="ltr">{{ point.code }}</span>
                        </td>
                        <td class="py-1.5 pe-2">
                            <input v-if="editable" class="field-input" maxlength="80" :value="point.name" :aria-label="t('product_dev.tech_pack.point_name')" @input="setPoint(index, { name: $event.target.value })" />
                            <span v-else>{{ point.name }}</span>
                        </td>
                        <td v-for="size in columns" :key="size" class="py-1.5 ps-2 text-end">
                            <input v-if="editable" class="field-input tabular text-end" inputmode="decimal" :value="point.values?.[size] ?? ''" :aria-label="`${point.code} ${size}`"
                                   @change="setPoint(index, { values: { ...point.values, [size]: number($event.target.value) } })" />
                            <span v-else class="tabular">{{ point.values?.[size] ?? '—' }}</span>
                        </td>
                        <td class="py-1.5 ps-2 text-end">
                            <input v-if="editable" class="field-input tabular text-end" inputmode="decimal" :value="point.tolerance ?? ''" :aria-label="t('product_dev.tech_pack.tolerance')"
                                   @change="setPoint(index, { tolerance: number($event.target.value) })" />
                            <span v-else class="tabular">{{ point.tolerance ?? '—' }}</span>
                        </td>
                        <td v-if="editable" class="py-1.5 ps-2 text-end">
                            <AppButton size="sm" variant="ghost" :icon="Trash2" :aria-label="t('product_dev.common.remove')" @click="removePoint(index)" />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="error" class="mt-2 text-[12.5px] text-bad" role="alert">{{ error }}</p>
        <AppButton v-if="editable" class="mt-3" size="sm" variant="secondary" :icon="Plus" @click="addPoint">{{ t('product_dev.tech_pack.add_point') }}</AppButton>
    </div>
</template>
