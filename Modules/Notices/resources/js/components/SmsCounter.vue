<script setup>
import { computed } from 'vue';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { smsParts, smsText } from '../lib';

/**
 * Live length of the SMS under the body: characters and SMS parts, counted
 * the way the server counts them (the title leads the text; a field counts
 * at a typical width on the server, so the estimate before sending is the
 * one to trust).
 */
const props = defineProps({
    title: { type: String, default: '' },
    body: { type: String, default: '' },
    label: { type: String, default: '' },
});
const info = computed(() => smsParts(smsText(props.title, props.body)));
</script>

<template>
    <p v-if="info.chars" class="text-[12.5px]" :class="info.parts > 1 ? 'text-warn' : 'text-muted'" aria-live="polite">
        <span v-if="label" class="font-medium">{{ label }}: </span>
        {{ t('notices.sms.counter', { chars: formatNumber(info.chars), parts: formatNumber(info.parts) }) }}
        <span v-if="info.unicode"> · {{ t('notices.sms.unicode') }}</span>
    </p>
</template>
