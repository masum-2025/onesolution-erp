<script setup>
/** Several of a list picked (states a step starts from, columns shown, fields the portal shows), in order. */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    options: { type: Array, required: true }, // [{ value, label }]
    label: { type: String, required: true },
});
const emit = defineEmits(['update:modelValue']);
function toggle(value) {
    const picked = props.modelValue ?? [];
    emit('update:modelValue', picked.includes(value) ? picked.filter((item) => item !== value) : [...picked, value]);
}
</script>

<template>
    <div class="flex flex-wrap gap-1.5" role="group" :aria-label="label">
        <button v-for="option in options" :key="option.value" type="button" :aria-pressed="(modelValue ?? []).includes(option.value)"
                class="rounded-full px-2.5 py-1 text-[12.5px] ring-1 transition"
                :class="(modelValue ?? []).includes(option.value) ? 'bg-brand-soft text-brand-text ring-brand/30' : 'bg-surface text-fg-2 ring-line hover:bg-subtle'"
                @click="toggle(option.value)">
            {{ option.label }}
        </button>
        <span v-if="!options.length" class="text-[12.5px] text-faint">—</span>
    </div>
</template>
