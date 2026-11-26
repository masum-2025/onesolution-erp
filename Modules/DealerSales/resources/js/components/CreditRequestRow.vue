<script setup>
import { computed, ref } from 'vue';
import { CheckCircle2, Undo2, X } from 'lucide-vue-next';
import { AppBadge, AppButton, confirmAction, toast } from '@/ui';
import { can, session } from '@/lib/session';
import { formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { money, requestTone } from '../lib';

/**
 * One credit change: what was asked (new limit and / or days, a hold, or
 * lifting it) against what it was, why, who asked and when, and, while it
 * waits, approve or send back (someone else than the one who asked) or take
 * it back (the one who asked). The server checks every step again. Emits
 * "changed" after a step.
 */
const props = defineProps({
    row: { type: Object, required: true },
    api: { type: Object, required: true },
    showDealer: Boolean,
});
const emit = defineEmits(['changed']);
const busy = ref(null);
const own = computed(() => props.row.requested_by_id === session.me?.user?.id);
const steps = computed(() => {
    if (props.row.status !== 'pending') return [];
    if (own.value) return can('dealer_sales.edit') ? ['cancel'] : [];
    return can('dealer_sales.approve') ? ['approve', 'reject'] : [];
});
const ICONS = { approve: CheckCircle2, reject: Undo2, cancel: X };
const VARIANTS = { approve: 'primary', reject: 'secondary', cancel: 'ghost' };

const change = computed(() => {
    const row = props.row;
    if (row.kind !== 'terms') return '';
    const parts = [];
    if (row.new_limit_minor !== null) parts.push(t('dealer_sales.credit.limit_change', { from: money(row.old_limit_minor, row.currency), to: money(row.new_limit_minor, row.currency) }));
    if (row.new_credit_days !== null) parts.push(t('dealer_sales.credit.days_change', { from: row.old_credit_days ?? '—', to: row.new_credit_days }));
    return parts.join(' · ');
});

async function step(name) {
    const confirmed = await confirmAction({
        title: t(`dealer_sales.request_steps.${name}_title`),
        message: t(`dealer_sales.request_steps.${name}_text`, { name: props.row.dealer_name ?? '' }),
        confirmLabel: t(`dealer_sales.request_steps.${name}`),
        reason: name === 'reject' ? 'required' : 'optional',
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        await props.api.creditRequestStep(props.row.id, name, { base_version: props.row.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) });
        toast.success(t(`dealer_sales.request_steps.${name}_done`));
        emit('changed');
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <li class="flex flex-wrap items-start gap-x-4 gap-y-2 px-5 py-3">
        <span class="min-w-0 flex-1">
            <span class="block text-[14px] font-medium">
                <RouterLink v-if="showDealer" :to="{ name: 'dealer-sales-dealer', params: { id: row.dealer_id } }" class="text-brand hover:underline">{{ row.dealer_name ?? '—' }}</RouterLink>
                <template v-if="showDealer"> · </template>{{ t(`dealer_sales.credit_kinds.${row.kind}`) }}
            </span>
            <span v-if="change" class="block text-[13px]">{{ change }}</span>
            <span class="block text-[13px] text-muted">{{ t('dealer_sales.credit.because', { reason: row.reason }) }}</span>
            <span class="block text-[12.5px] text-muted">{{ t('dealer_sales.credit.asked_by', { name: row.requested_by ?? '—', when: formatDateTime(row.created_at) }) }}</span>
            <span v-if="row.decided_by" class="block text-[12.5px] text-muted">{{ t(`dealer_sales.credit.decided_${row.status}`, { name: row.decided_by, when: formatDateTime(row.decided_at) }) }}<template v-if="row.decision_note"> — {{ row.decision_note }}</template></span>
            <span v-if="row.status === 'pending' && own && !steps.length" class="block text-[12.5px] text-muted">{{ t('dealer_sales.credit.own_waiting') }}</span>
        </span>
        <AppBadge :tone="requestTone(row.status)" dot>{{ t(`dealer_sales.request_status.${row.status}`) }}</AppBadge>
        <div v-if="steps.length" class="flex w-full flex-wrap gap-2 print:hidden">
            <AppButton v-for="name in steps" :key="name" size="sm" :variant="VARIANTS[name]" :icon="ICONS[name]" :loading="busy === name" @click="step(name)">{{ t(`dealer_sales.request_steps.${name}`) }}</AppButton>
        </div>
    </li>
</template>
