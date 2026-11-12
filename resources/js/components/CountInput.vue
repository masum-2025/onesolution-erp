<script setup>
import { ref, watch } from 'vue';
import { wholeNumber } from '@/lib/numbers';

/**
 * A count field (pieces, quantity, age, decimals): people type Bangla or
 * Latin digits, the model is a whole number, or null while it is empty or
 * not a whole number within min..max. Used instead of type="number", which
 * refuses Bangla digits.
 *
 *   <CountInput :id="id" v-model="line.quantity" :min="1" />
 */
const props = defineProps({
    modelValue: { type: [Number, String], default: null },
    min: { type: Number, default: 0 },
    max: { type: Number, default: Number.MAX_SAFE_INTEGER },
});
const emit = defineEmits(['update:modelValue']);

const show = (value) => (value === null || value === undefined ? '' : String(value));
const text = ref(show(props.modelValue));
const read = (value) => wholeNumber(value, { min: props.min, max: props.max });
// Set from outside (a reset, a suggested count): show it, unless it is what is already typed.
watch(() => props.modelValue, (value) => {
    if (read(text.value) !== (value === '' ? null : value)) text.value = show(value);
});

function typed(event) {
    text.value = event.target.value;
    emit('update:modelValue', read(text.value));
}
</script>

<template>
    <input :value="text" :aria-invalid="(text.trim() !== '' && read(text) === null) || undefined" inputmode="numeric" autocomplete="off" class="field-input tabular" dir="ltr" @input="typed" />
</template>
