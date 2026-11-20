<script setup>
import { computed, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { currentOrganization } from '@/lib/session';
import { formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { stagePercent } from '../lib';

/**
 * One L/C at a glance: its value, what was shipped, presented to the bank,
 * accepted, realised (and short), still to come, charges and retention,
 * and the BTB L/Cs used, paid and left; all worked out by the server.
 */
const props = defineProps({
    lcId: { type: String, required: true },
    version: { type: Number, default: 0 },
});
const api = factoryApi(currentOrganization().id);
const position = ref(null);
const failed = ref(false);
watch(() => [props.lcId, props.version], async () => {
    failed.value = false;
    try {
        position.value = (await api.lcPosition(props.lcId)).data;
    } catch {
        failed.value = true;
    }
}, { immediate: true });
const money = (minor) => formatMoney({ amount: minor, currency: position.value?.currency });
const steps = computed(() => {
    const p = position.value;
    if (!p) return [];
    return [
        { key: 'shipped', minor: p.shipped_minor },
        { key: 'presented', minor: p.presented_minor },
        { key: 'accepted', minor: p.accepted_minor },
        { key: 'realised', minor: p.realised_minor },
    ].map((step) => ({ ...step, percent: stagePercent(step.minor, p.amount_minor) }));
});
</script>

<template>
    <section class="card">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
            <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.position.title') }}</h2>
            <RouterLink :to="{ name: 'fac-realisations' }" class="text-[12.5px] text-brand hover:underline">{{ t('factory_erp.position.dues_link') }}</RouterLink>
        </header>
        <p v-if="failed" class="px-5 py-4 text-[13px] text-bad" role="alert">{{ t('factory_erp.position.failed') }}</p>
        <p v-else-if="!position" class="px-5 py-4 text-[13px] text-muted">{{ t('factory_erp.realisations.loading') }}</p>
        <div v-else class="grid gap-5 p-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <ul class="space-y-3">
                <li v-for="step in steps" :key="step.key">
                    <div class="flex items-baseline justify-between gap-3 text-[13px]">
                        <span class="text-muted">{{ t(`factory_erp.position.${step.key}`) }}</span>
                        <span class="tabular font-semibold text-fg">{{ money(step.minor) }} <span class="text-[12px] font-normal text-muted">· {{ formatNumber(step.percent) }}%</span></span>
                    </div>
                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="step.percent" aria-valuemin="0" aria-valuemax="100" :aria-label="t(`factory_erp.position.${step.key}`)">
                        <div class="h-full rounded-full bg-brand" :style="{ inlineSize: `${step.percent}%` }" />
                    </div>
                </li>
                <li class="text-[12.5px] text-muted">{{ t('factory_erp.position.value_text', { value: money(position.amount_minor), ceiling: money(position.ceiling_minor) }) }}</li>
            </ul>
            <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-[13px]">
                <div><dt class="text-muted">{{ t('factory_erp.position.outstanding') }}</dt><dd class="tabular font-semibold" :class="position.outstanding_minor > 0 ? 'text-warn' : 'text-fg'">{{ money(position.outstanding_minor) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.position.short') }}</dt><dd class="tabular font-semibold">{{ money(position.short_minor) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.position.charges') }}</dt><dd class="tabular font-semibold">{{ money(position.charges_minor) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.position.erq') }}</dt><dd class="tabular font-semibold">{{ money(position.erq_minor) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.position.btb_used') }}</dt><dd class="tabular font-semibold">{{ money(position.btb.used_minor) }} <span class="text-[12px] font-normal text-muted">· {{ formatNumber(position.btb.used_bp / 100) }}%</span></dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.position.btb_left') }}</dt><dd class="tabular font-semibold" :class="position.btb.left_minor < 0 ? 'text-bad' : 'text-fg'">{{ money(position.btb.left_minor) }}</dd></div>
                <div class="col-span-2"><dt class="text-muted">{{ t('factory_erp.position.btb_paid') }}</dt><dd class="tabular font-semibold">{{ money(position.btb.paid_minor) }}</dd></div>
            </dl>
        </div>
    </section>
</template>
