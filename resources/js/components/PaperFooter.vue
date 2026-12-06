<script setup>
import { computed } from 'vue';
import { companyPaper } from '@/lib/paper';

/** The company's own line at the end of its papers (General settings); nothing when it has none. */
const props = defineProps({ source: { type: Object, default: undefined }, locale: { type: String, default: undefined } });
const footer = computed(() => companyPaper(props.source, props.locale || undefined)?.footer);
</script>

<template>
    <p v-if="footer" class="mt-4 whitespace-pre-line text-center font-sans text-[12px] opacity-75">{{ footer }}</p>
</template>
