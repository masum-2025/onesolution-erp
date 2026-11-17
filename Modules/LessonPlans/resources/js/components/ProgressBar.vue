<script setup>
import { computed } from 'vue';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';

/**
 * How far a subject has gone: the filled bar is what was taught, the thin
 * mark is where it should be by today. Colour plus text, never colour alone.
 */
const props = defineProps({
    done: { type: Number, default: 0 },
    due: { type: Number, default: 0 },
    tone: { type: String, default: 'ok' }, // ok | warn | bad | neutral
    showText: { type: Boolean, default: true },
});
const fill = computed(() => ({ ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad', neutral: 'bg-line-strong' })[props.tone] ?? 'bg-ok');
const clamp = (value) => Math.max(0, Math.min(100, Number(value) || 0));
</script>

<template>
    <div class="min-w-[8rem]">
        <div
            class="relative h-2 overflow-hidden rounded-full bg-subtle ring-1 ring-inset ring-line"
            role="img"
            :aria-label="t('lesson_plans.progress.bar_label', { done: formatNumber(done), due: formatNumber(due) })"
        >
            <div class="h-full rounded-full" :class="fill" :style="{ inlineSize: `${clamp(done)}%` }" />
            <div v-if="due > 0" class="absolute inset-block-0 w-0.5 bg-fg/60" :style="{ insetInlineStart: `calc(${clamp(due)}% - 1px)` }" />
        </div>
        <p v-if="showText" class="mt-1 text-[12px] text-muted tabular">
            {{ t('lesson_plans.progress.bar_text', { done: formatNumber(done), due: formatNumber(due) }) }}
        </p>
    </div>
</template>
