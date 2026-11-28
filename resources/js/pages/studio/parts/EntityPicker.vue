<script setup>
import { computed } from 'vue';
import { AppSegmented } from '@/ui';
import { i18n, t } from '@/lib/i18n';
import { labelOf } from '@/lib/studio';

/** Which kind of record a tab works on. */
const props = defineProps({ modelValue: { type: String, default: '' }, entities: { type: Object, required: true } });
defineEmits(['update:modelValue']);
const options = computed(() => Object.entries(props.entities).map(([name, entity]) => ({ value: name, label: labelOf(entity.label, i18n.locale) || name })));
</script>

<template>
    <div v-if="options.length > 1" class="overflow-x-auto">
        <AppSegmented :model-value="modelValue" :options="options" :label="t('studio.entities.pick')" size="sm" @update:model-value="$emit('update:modelValue', $event)" />
    </div>
</template>
