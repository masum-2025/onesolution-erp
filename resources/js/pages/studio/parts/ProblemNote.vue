<script setup>
import { computed, inject } from 'vue';
import { problemsAt } from '@/lib/studio';

/** The checker's problems at a place of the blueprint (and inside it), shown next to it. */
const props = defineProps({ at: { type: String, required: true }, exact: Boolean });
const studio = inject('studio');
const found = computed(() => (props.exact ? (studio.problems.value ?? []).filter((problem) => problem.path === props.at) : problemsAt(studio.problems.value, props.at)));
</script>

<template>
    <ul v-if="found.length" class="grid gap-0.5 text-[12px] text-bad" role="alert">
        <li v-for="(problem, index) in found" :key="index" dir="ltr">{{ problem.message }}</li>
    </ul>
</template>
