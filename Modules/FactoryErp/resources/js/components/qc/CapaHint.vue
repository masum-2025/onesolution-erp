<script setup>
import { computed } from 'vue';
import { ClipboardCheck } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import { t } from '@/lib/i18n';

/**
 * After a failed check: the CAPA the company's rule opened (or one already
 * there), or a button to open one filled in with the problem (rule "suggest").
 */
const props = defineProps({
    hint: { type: Object, default: null },
    source: { type: Object, required: true },
});
const prefill = computed(() => ({ name: 'fac-capas', query: { new: '1', source_kind: props.source.kind, source_id: props.source.id, title: props.source.title ?? '', problem: props.source.problem ?? '' } }));
</script>

<template>
    <div v-if="hint" class="flex flex-wrap items-center gap-3 rounded-xl border border-bad/40 bg-bad-soft px-4 py-3 text-[13.5px] text-fg" role="status">
        <ClipboardCheck class="size-5 shrink-0 text-bad" aria-hidden="true" />
        <p class="min-w-0 flex-1">{{ hint.capa_id ? t(hint.mode === 'auto' ? 'factory_erp.capas.hint_auto' : 'factory_erp.capas.hint_exists', { number: hint.number }) : t('factory_erp.capas.hint_suggest') }}</p>
        <AppButton v-if="hint.capa_id" size="sm" :to="{ name: 'fac-capa', params: { id: hint.capa_id } }">{{ t('factory_erp.capas.open_it') }}</AppButton>
        <AppButton v-else size="sm" variant="primary" :to="prefill">{{ t('factory_erp.capas.new') }}</AppButton>
    </div>
</template>
