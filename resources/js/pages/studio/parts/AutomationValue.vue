<script setup>
import { computed } from 'vue';
import { i18n, t } from '@/lib/i18n';
import { asObject, labelOf } from '@/lib/studio';

/** A fixed value for a field in an automation, in the field's own kind of input ("today" for a date). */
const props = defineProps({ field: { type: Object, required: true }, modelValue: { type: [String, Number, Boolean], default: '' }, id: { type: String, default: undefined } });
const emit = defineEmits(['update:modelValue']);
const options = computed(() => Object.entries(asObject(props.field.options)).map(([value, label]) => ({ value, label: labelOf(label, i18n.locale) || value })));
const whole = (value) => (value === '' ? 0 : Math.trunc(Number(value)) || 0);
</script>

<template>
    <select v-if="field.type === 'enum'" :id="id" :value="modelValue" class="field-input" @change="emit('update:modelValue', $event.target.value)">
        <option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option>
    </select>
    <label v-else-if="field.type === 'boolean'" class="inline-flex items-center gap-2 text-[13px]">
        <input :id="id" type="checkbox" class="size-4" :checked="modelValue === true" @change="emit('update:modelValue', $event.target.checked)" />
        {{ modelValue === true ? t('studio.automations.yes') : t('studio.automations.no') }}
    </label>
    <div v-else-if="field.type === 'date'" class="flex flex-wrap items-center gap-3">
        <label class="inline-flex items-center gap-2 text-[13px]">
            <input type="checkbox" class="size-4" :checked="modelValue === 'today'" @change="emit('update:modelValue', $event.target.checked ? 'today' : '')" />
            {{ t('studio.automations.today') }}
        </label>
        <input v-if="modelValue !== 'today'" :id="id" type="date" :value="modelValue" class="field-input w-44" @change="emit('update:modelValue', $event.target.value)" />
    </div>
    <div v-else-if="['integer', 'quantity', 'money'].includes(field.type)" class="flex flex-wrap items-center gap-2">
        <input :id="id" type="number" step="1" :min="field.type === 'money' ? 0 : undefined"
               :value="modelValue" class="field-input w-40" dir="ltr" @change="emit('update:modelValue', whole($event.target.value))" />
        <span v-if="field.type !== 'integer'" class="text-[12px] text-muted">{{ t(`studio.automations.${field.type}_unit`) }}</span>
    </div>
    <textarea v-else-if="field.type === 'long_text'" :id="id" :value="modelValue" rows="2" maxlength="5000" class="field-input" @input="emit('update:modelValue', $event.target.value)" />
    <input v-else :id="id" :value="modelValue" class="field-input" :maxlength="field.max ?? 150" @input="emit('update:modelValue', $event.target.value)" />
</template>
