<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, CheckCircle2, Lock, Pencil, Send, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import TargetDialog from '../components/TargetDialog.vue';
import { percent, reachedTone, targetAmount, targetTone } from '../lib';
import { useSteps } from '../steps';

/**
 * One dealer target: its days and what it counts, and a line per dealer
 * (the dealers the person looks after) with the amount, what has been
 * delivered less returns, and a bar of how far it has got (colour always
 * with the percent). Draft or sent back: changed and sent; someone other
 * than the maker approves or sends it back; an approver closes an active one.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => ts.target(route.params.id));
const target = computed(() => resource.data.value?.data ?? null);
const allowed = computed(() => target.value?.can ?? {});
const STEP_ORDER = ['submit', 'approve', 'reject', 'close'];
const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, close: Lock };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', close: 'danger-soft' };
const steps = computed(() => STEP_ORDER.filter((name) => allowed.value[name]));
const { step, isBusy } = useSteps('target_steps', ts.targetStep, () => resource.reload());
const amount = (value) => targetAmount(value, target.value.basis, target.value.currency);
const counts = (line) => (line.item_id ? `${line.item_name ?? '—'}` : line.category_id ? t('trade_schemes.scheme.category', { name: line.category_name ?? '—' }) : t('trade_schemes.target.all_items'));
const barWidth = (bp) => `${Math.min(100, bp / 100)}%`;
const totals = computed(() => {
    const lines = target.value?.lines ?? [];
    const amountSum = lines.reduce((sum, line) => sum + line.amount, 0);
    const achieved = lines.reduce((sum, line) => sum + line.achieved, 0);
    return { amount: amountSum, achieved, bp: amountSum > 0 ? Math.floor((achieved * 10000) / amountSum) : 0 };
});
const editing = ref(false);
function saved() {
    editing.value = false;
    resource.reload();
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.target',
    columns: [
        { key: 'dealer_number', label: t('trade_schemes.fields.dealer_number') },
        { key: 'dealer_name', label: t('trade_schemes.fields.dealer') },
        { key: 'counts', label: t('trade_schemes.target_form.counts'), value: counts },
        { key: 'amount', label: t('trade_schemes.fields.target_amount'), value: (row) => amount(row.amount) },
        { key: 'achieved', label: t('trade_schemes.fields.achieved'), value: (row) => amount(row.achieved) },
        { key: 'achievement_bp', label: t('trade_schemes.fields.reached'), value: (row) => percent(row.achievement_bp) },
    ],
    rows: target.value?.lines ?? [],
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.target" :title="target?.name ?? t('trade_schemes.target.title')" :description="target ? `${target.number} · ${t(`trade_schemes.target_bases.${target.basis}`)} · ${t(`trade_schemes.periods.${target.period}`)}` : ''"
               width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'trade-schemes-targets' }">{{ t('trade_schemes.targets.title') }}</AppButton>
            <AppButton v-if="allowed.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('trade_schemes.common.edit') }}</AppButton>
        </template>

        <template v-if="target">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="targetTone(target.status)" dot>{{ t(`trade_schemes.target_status.${target.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ formatDate(target.starts_on) }} – {{ formatDate(target.ends_on) }}</span>
                </div>
                <p v-if="target.status_reason && target.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.sent_back', { reason: target.status_reason }) }}</p>
                <p v-else-if="target.status_reason && target.status === 'closed'" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('trade_schemes.target.closed_because', { reason: target.status_reason }) }}</p>
                <p v-if="target.status === 'pending' && !allowed.approve" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.waiting') }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.target_amount') }}</dt><dd class="text-[18px] font-semibold tabular-nums">{{ amount(totals.amount) }}</dd></div>
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.achieved') }}</dt><dd class="text-[18px] font-semibold tabular-nums">{{ amount(totals.achieved) }}</dd></div>
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.reached') }}</dt><dd><AppBadge :tone="reachedTone(totals.bp)">{{ percent(totals.bp) }}</AppBadge></dd></div>
                    <div v-if="target.created_by"><dt class="text-muted">{{ t('trade_schemes.fields.created_by') }}</dt><dd>{{ target.created_by }}</dd></div>
                    <div v-if="target.submitted_by"><dt class="text-muted">{{ t('trade_schemes.fields.submitted_by') }}</dt><dd>{{ target.submitted_by }}</dd></div>
                    <div v-if="target.approved_by"><dt class="text-muted">{{ t('trade_schemes.fields.approved_by') }}</dt><dd>{{ target.approved_by }} · {{ formatDate(target.approved_at) }}</dd></div>
                    <div v-if="target.note" class="sm:col-span-3"><dt class="text-muted">{{ t('trade_schemes.fields.note') }}</dt><dd class="whitespace-pre-line">{{ target.note }}</dd></div>
                </dl>
                <p class="mt-3 text-[12.5px] text-muted">{{ t('trade_schemes.target.achieved_hint') }}</p>
                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="isBusy(target, name)" @click="step(name, target, target.name)">{{ t(`trade_schemes.target_steps.${name}`) }}</AppButton>
                </div>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.target.lines') }}</h2>
                <p v-if="!target.lines.length" class="px-5 py-4 text-[13px] text-muted">{{ t('trade_schemes.target.no_lines') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="line in target.lines" :key="line.id" class="px-5 py-3">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ line.dealer_name ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.dealer_number }}</span></span>
                                <span class="block text-[12.5px] text-muted">{{ counts(line) }}</span>
                            </span>
                            <span class="text-end text-[13px] font-medium tabular-nums">{{ amount(line.achieved) }} / {{ amount(line.amount) }}</span>
                            <AppBadge :tone="reachedTone(line.achievement_bp)">{{ percent(line.achievement_bp) }}</AppBadge>
                        </div>
                        <span class="mt-2 block h-1.5 overflow-hidden rounded-full bg-surface-2" role="img" :aria-label="t('trade_schemes.target.reached_aria', { pct: percent(line.achievement_bp) })">
                            <span class="block h-full rounded-full" :class="{ ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad' }[reachedTone(line.achievement_bp)]" :style="{ inlineSize: barWidth(line.achievement_bp) }" />
                        </span>
                    </li>
                </ul>
            </section>
        </template>

        <TargetDialog :open="editing" :api="ts" :target="target" @close="editing = false" @saved="saved" />
    </PageFrame>
</template>
