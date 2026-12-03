<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, CheckCircle2, CircleStop, HandCoins, Pencil, Send, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import SchemeDialog from '../components/SchemeDialog.vue';
import { money, percent, qty, schemeTone } from '../lib';

/**
 * One trade scheme: who it is for, its days and budget, the items it counts,
 * its slabs with the reward each gives, and what it has cost so far by kind.
 * A draft or sent-back scheme is changed and sent; someone other than the
 * maker approves it or sends it back with a reason; an active one is ended
 * by an approver. An ended cash-back scheme is claimed for its dealers.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => ts.scheme(route.params.id));
const scheme = computed(() => resource.data.value?.data ?? null);
const allowed = computed(() => scheme.value?.can ?? {});
const STEP_ORDER = ['submit', 'approve', 'reject', 'end'];
const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, end: CircleStop };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', end: 'danger' };
const steps = computed(() => STEP_ORDER.filter((name) => allowed.value[name]));
const mayClaim = computed(() => scheme.value?.kind === 'cash_back' && scheme.value?.status === 'ended' && can('trade_schemes.settle'));
const forText = computed(() => {
    const row = scheme.value;
    if (!row) return '';
    return row.dealer_name ?? ([row.tier_name, row.territory_name].filter(Boolean).join(' · ') || t('trade_schemes.for.all'));
});
const threshold = (value) => (scheme.value.basis === 'quantity' ? qty(value) : money(value, scheme.value.currency));
function reward(slab) {
    if (slab.discount_bp) return t('trade_schemes.rewards.discount_text', { pct: percent(slab.discount_bp) });
    if (slab.cash_back_bp) return t('trade_schemes.rewards.cash_back_text', { pct: percent(slab.cash_back_bp) });
    return t(slab.repeat ? 'trade_schemes.rewards.goods_repeat_text' : 'trade_schemes.rewards.goods_text', { qty: qty(slab.free_quantity_milli), item: slab.free_item_name ?? '—' });
}

const busy = ref(null);
async function step(name) {
    const row = scheme.value;
    const confirmed = await confirmAction({
        title: t(`trade_schemes.scheme_steps.${name}_title`, { name: row.name }),
        message: t(`trade_schemes.scheme_steps.${name}_text`),
        confirmLabel: t(`trade_schemes.scheme_steps.${name}`),
        ...(name === 'reject' ? { reason: 'required' } : name === 'end' ? { reason: 'optional' } : {}),
        danger: name === 'end',
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        await ts.schemeStep(row.id, name, { base_version: row.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) });
        toast.success(t(`trade_schemes.scheme_steps.${name}_done`));
        resource.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
async function claim() {
    const confirmed = await confirmAction({
        title: t('trade_schemes.scheme.claim_title', { name: scheme.value.name }),
        message: t('trade_schemes.scheme.claim_text'),
        confirmLabel: t('trade_schemes.scheme.claim'),
    });
    if (!confirmed) return;
    busy.value = 'claim';
    try {
        const { data } = await ts.claimScheme(scheme.value.id);
        toast.success(t('trade_schemes.scheme.claimed', { count: data.length }));
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
const editing = ref(false);
function saved() {
    editing.value = false;
    resource.reload();
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.scheme',
    columns: [
        { key: 'threshold', label: t(scheme.value?.basis === 'value' ? 'trade_schemes.scheme_form.from_value' : 'trade_schemes.scheme_form.from_qty'), value: (row) => threshold(row.threshold) },
        { key: 'reward', label: t('trade_schemes.scheme_form.reward'), value: reward },
    ],
    rows: scheme.value?.slabs ?? [],
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.scheme" :title="scheme?.name ?? t('trade_schemes.scheme.title')" :description="scheme ? `${scheme.number} · ${t(`trade_schemes.kinds.${scheme.kind}`)}` : ''" width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'trade-schemes-schemes' }">{{ t('trade_schemes.schemes.title') }}</AppButton>
            <AppButton v-if="allowed.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('trade_schemes.common.edit') }}</AppButton>
        </template>

        <template v-if="scheme">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="schemeTone(scheme.status)" dot>{{ t(`trade_schemes.scheme_status.${scheme.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ t(`trade_schemes.bases.${scheme.basis}`) }} · {{ scheme.currency }}</span>
                </div>
                <p v-if="scheme.status_reason && scheme.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.sent_back', { reason: scheme.status_reason }) }}</p>
                <p v-else-if="scheme.status_reason && scheme.status === 'ended'" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.ended_because', { reason: scheme.status_reason }) }}</p>
                <p v-if="scheme.status === 'pending' && !allowed.approve" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.waiting') }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.for') }}</dt><dd>{{ forText }}</dd></div>
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.days') }}</dt><dd>{{ formatDate(scheme.starts_on) }} – {{ formatDate(scheme.ends_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.budget') }}</dt>
                        <dd><RouterLink v-if="scheme.budget_id" :to="{ name: 'trade-schemes-budget', params: { id: scheme.budget_id } }" class="text-brand hover:underline">{{ scheme.budget_name ?? '—' }}</RouterLink><template v-else>{{ t('trade_schemes.scheme_form.no_budget') }}</template></dd></div>
                    <div v-if="scheme.created_by"><dt class="text-muted">{{ t('trade_schemes.fields.created_by') }}</dt><dd>{{ scheme.created_by }}</dd></div>
                    <div v-if="scheme.submitted_by"><dt class="text-muted">{{ t('trade_schemes.fields.submitted_by') }}</dt><dd>{{ scheme.submitted_by }}</dd></div>
                    <div v-if="scheme.approved_by"><dt class="text-muted">{{ t('trade_schemes.fields.approved_by') }}</dt><dd>{{ scheme.approved_by }} · {{ formatDate(scheme.approved_at) }}</dd></div>
                    <div v-if="scheme.note" class="sm:col-span-3"><dt class="text-muted">{{ t('trade_schemes.fields.note') }}</dt><dd class="whitespace-pre-line">{{ scheme.note }}</dd></div>
                </dl>
                <div v-if="steps.length || mayClaim || (scheme.kind === 'cash_back' && scheme.status === 'ended')" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="busy === name" @click="step(name)">{{ t(`trade_schemes.scheme_steps.${name}`) }}</AppButton>
                    <AppButton v-if="mayClaim" variant="secondary" :icon="HandCoins" :loading="busy === 'claim'" @click="claim">{{ t('trade_schemes.scheme.claim') }}</AppButton>
                    <AppButton v-if="scheme.kind === 'cash_back' && scheme.status === 'ended'" variant="ghost" :to="{ name: 'trade-schemes-claims', query: { scheme_id: scheme.id } }">{{ t('trade_schemes.run.see_claims') }}</AppButton>
                </div>
            </section>

            <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.scheme_form.slabs') }}</h2>
                    <ul class="divide-y divide-line text-[13.5px]">
                        <li v-for="slab in scheme.slabs" :key="slab.threshold" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-2.5">
                            <span class="flex-1">{{ t('trade_schemes.scheme.from', { amount: threshold(slab.threshold) }) }}</span>
                            <span class="font-medium">{{ reward(slab) }}</span>
                        </li>
                    </ul>
                </section>
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.scheme_form.items') }}</h2>
                    <p v-if="!scheme.items.length" class="px-5 py-3 text-[13px] text-muted">{{ t('trade_schemes.scheme.every_item') }}</p>
                    <ul v-else class="divide-y divide-line text-[13.5px]">
                        <li v-for="(item, index) in scheme.items" :key="index" class="flex flex-wrap items-center gap-x-3 px-5 py-2.5">
                            <span class="flex-1">
                                <template v-if="item.item_id">{{ item.item_name ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ item.sku }}</span></template>
                                <template v-else>{{ t('trade_schemes.scheme.category', { name: item.category_name ?? '—' }) }}</template>
                            </span>
                            <span v-if="item.min_quantity_milli" class="text-muted tabular-nums">{{ t('trade_schemes.scheme.at_least', { qty: qty(item.min_quantity_milli) }) }}</span>
                        </li>
                    </ul>
                </section>
            </div>

            <section class="card mt-5 p-5">
                <h2 class="mb-3 text-[14.5px] font-semibold">{{ t('trade_schemes.scheme.cost') }}</h2>
                <p class="text-[22px] font-semibold tabular-nums">{{ money(scheme.spent_minor, scheme.currency) }}</p>
                <ul v-if="Object.keys(scheme.spent_by_kind ?? {}).length" class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-[13px] text-muted">
                    <li v-for="(amount, kind) in scheme.spent_by_kind" :key="kind">{{ t(`trade_schemes.spent_kinds.${kind}`) }}: <span class="font-medium text-fg tabular-nums">{{ money(amount, scheme.currency) }}</span></li>
                </ul>
                <p v-else class="mt-1 text-[13px] text-muted">{{ t('trade_schemes.scheme.no_cost') }}</p>
            </section>
        </template>

        <SchemeDialog :open="editing" :api="ts" :scheme="scheme" @close="editing = false" @saved="saved" />
    </PageFrame>
</template>
