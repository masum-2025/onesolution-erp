<script setup>
import { t } from '@/lib/i18n';

/** A label in English and Bangla, side by side (both are required by the generator). */
const props = defineProps({
    modelValue: { type: Object, default: () => ({ en: '', bn: '' }) },
    label: { type: String, required: true },
    maxlength: { type: Number, default: 150 },
    invalid: Boolean,
});
const emit = defineEmits(['update:modelValue']);
const set = (locale, value) => emit('update:modelValue', { en: props.modelValue?.en ?? '', bn: props.modelValue?.bn ?? '', [locale]: value });
</script>

<template>
    <div class="grid min-w-0 gap-1.5 sm:grid-cols-2" role="group" :aria-label="label">
        <input :value="modelValue?.en ?? ''" class="field-input" lang="en" dir="ltr" :maxlength="maxlength" :placeholder="t('studio.words.english')"
               :aria-label="`${label} (${t('studio.words.english')})`" :aria-invalid="invalid && !modelValue?.en" @input="set('en', $event.target.value)" />
        <input :value="modelValue?.bn ?? ''" class="field-input" lang="bn" :maxlength="maxlength" :placeholder="t('studio.words.bangla')"
               :aria-label="`${label} (${t('studio.words.bangla')})`" :aria-invalid="invalid && !modelValue?.bn" @input="set('bn', $event.target.value)" />
    </div>
</template>
