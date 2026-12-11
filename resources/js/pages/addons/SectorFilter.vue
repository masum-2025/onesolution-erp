<script setup>
import { t } from '@/lib/i18n';

defineProps({ options: { type: Array, required: true } }); // [{ key, label }]
const sector = defineModel('sector', { type: String, required: true });
const only = defineModel('only', { type: Boolean, required: true });
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <select v-model="sector" class="field-input w-full sm:w-52" :aria-label="t('addons.sector.label')" data-sector-filter>
            <option value="">{{ t('addons.sector.all') }}</option>
            <option v-for="option in options" :key="option.key" :value="option.key">{{ option.label }}</option>
        </select>
        <label v-if="sector" class="flex min-h-9 items-center gap-2 text-[13.5px]">
            <input v-model="only" type="checkbox" class="size-4 rounded accent-brand" />
            {{ t('addons.sector.only') }}
        </label>
    </div>
</template>
