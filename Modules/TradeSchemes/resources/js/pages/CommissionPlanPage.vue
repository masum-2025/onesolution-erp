<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Calculator, CheckCircle2, CircleStop, Pencil, Send, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import CommissionPlanDialog from '../components/CommissionPlanDialog.vue';
import RunDialog from '../components/RunDialog.vue';
import { money, percent, runTone, targetTone } from '../lib';
import { useSteps } from '../steps';

/**
 * One commission plan: its basis, who it is for (a target or a kind /
 * territory and days) and its slabs, with the runs worked out for it.
 * Draft or sent back: changed and sent; someone other than the maker
 * approves or sends it back; an approver ends an active one. Someone with
 * trade_schemes.settle works out a run for a finished period.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const resource = useResource(() => ts.plan(route.params.id));
const plan = computed(() => resource.data.value?.data ?? null);
const runs = useResource(() => ts.runs({ plan_id: route.params.id, per_page: 50 }));
const allowed = computed(() => plan.value?.can ?? {});
const STEP_ORDER = ['submit', 'approve', 'reject', 'end'];
const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, end: CircleStop };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', end: 'danger-soft' };
const steps = computed(() => STEP_ORDER.filter((name) => allowed.value[name]));
const { step, isBusy } = useSteps('plan_steps', ts.planStep, () => resource.reload());
const forText = computed(() => {
    const row = plan.value;
    if (!row) return '';
    return [row.tier_name, row.territory_name].filter(Boolean).join(' · ') || t('trade_schemes.for.all');
});
const editing = ref(false);
function saved() {
    editing.value = false;
    resource.reload();
}
const running = ref(false);
function ran(data) {
    running.value = false;
    router.push({ name: 'trade-schemes-run', params: { id: data.id } });
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.commission_plan',
    columns: [
        { key: 'min_achievement_pct', label: t('trade_schemes.plan_form.from_pct'), value: (row) => `${row.min_achievement_pct}%` },
        { key: 'rate_bp', label: t('trade_schemes.fields.rate'), value: (row) => percent(row.rate_bp) },
    ],
    rows: plan.value?.slabs ?? [],
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.plan" :title="plan?.name ?? t('trade_schemes.plan.title')" :description="plan ? `${plan.number} · ${t(`trade_schemes.commission_bases.${plan.basis}`)}` : ''" width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'trade-schemes-commission' }">{{ t('trade_schemes.commission.title') }}</AppButton>
            <AppButton v-if="allowed.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('trade_schemes.common.edit') }}</AppButton>
            <AppButton v-if="allowed.run" variant="primary" :icon="Calculator" @click="running = true">{{ t('trade_schemes.plan.work_out') }}</AppButton>
        </template>

        <template v-if="plan">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="targetTone(plan.status)" dot>{{ t(`trade_schemes.plan_status.${plan.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ formatDate(plan.starts_on) }} – {{ formatDate(plan.ends_on) }} · {{ plan.currency }}</span>
                </div>
                <p v-if="plan.status_reason && plan.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.sent_back', { reason: plan.status_reason }) }}</p>
                <p v-else-if="plan.status_reason && plan.status === 'ended'" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.ended_because', { reason: plan.status_reason }) }}</p>
                <p v-if="plan.status === 'pending' && !allowed.approve" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.waiting') }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.commission_basis') }}</dt><dd>{{ t(`trade_schemes.commission_bases.${plan.basis}`) }}</dd></div>
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.for') }}</dt>
                        <dd><RouterLink v-if="plan.target_id" :to="{ name: 'trade-schemes-target', params: { id: plan.target_id } }" class="text-brand hover:underline">{{ t('trade_schemes.commission.by_target', { target: plan.target_number }) }}</RouterLink><template v-else>{{ forText }}</template></dd></div>
                    <div v-if="plan.created_by"><dt class="text-muted">{{ t('trade_schemes.fields.created_by') }}</dt><dd>{{ plan.created_by }}</dd></div>
                    <div v-if="plan.submitted_by"><dt class="text-muted">{{ t('trade_schemes.fields.submitted_by') }}</dt><dd>{{ plan.submitted_by }}</dd></div>
                    <div v-if="plan.approved_by"><dt class="text-muted">{{ t('trade_schemes.fields.approved_by') }}</dt><dd>{{ plan.approved_by }} · {{ formatDate(plan.approved_at) }}</dd></div>
                    <div v-if="plan.note" class="sm:col-span-3"><dt class="text-muted">{{ t('trade_schemes.fields.note') }}</dt><dd class="whitespace-pre-line">{{ plan.note }}</dd></div>
                </dl>
                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="isBusy(plan, name)" @click="step(name, plan, plan.name)">{{ t(`trade_schemes.plan_steps.${name}`) }}</AppButton>
                </div>
            </section>

            <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.scheme_form.slabs') }}</h2>
                    <p v-if="!plan.slabs.length" class="px-5 py-3 text-[13px] text-muted">{{ t('trade_schemes.plan.no_slabs') }}</p>
                    <ul v-else class="divide-y divide-line text-[13.5px]">
                        <li v-for="slab in plan.slabs" :key="slab.min_achievement_pct" class="flex flex-wrap items-center gap-x-4 px-5 py-2.5">
                            <span class="flex-1">{{ plan.target_id ? t('trade_schemes.plan.from_reached', { pct: slab.min_achievement_pct }) : t('trade_schemes.plan.flat') }}</span>
                            <span class="font-medium">{{ t('trade_schemes.plan.rate_of', { rate: percent(slab.rate_bp), basis: t(`trade_schemes.commission_bases.${plan.basis}`) }) }}</span>
                        </li>
                    </ul>
                </section>
                <section class="card">
                    <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.plan.runs') }}</h2>
                    <p v-if="runs.loading.value" class="px-5 py-3 text-[13px] text-muted">{{ t('trade_schemes.common.loading') }}</p>
                    <p v-else-if="!(runs.data.value?.data ?? []).length" class="px-5 py-3 text-[13px] text-muted">{{ t('trade_schemes.plan.no_runs') }}</p>
                    <ul v-else class="divide-y divide-line text-[13.5px]">
                        <li v-for="row in runs.data.value.data" :key="row.id">
                            <RouterLink :to="{ name: 'trade-schemes-run', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 px-5 py-2.5 hover:bg-surface-2">
                                <span class="flex-1"><span class="font-mono text-[12px]" dir="ltr">{{ row.number }}</span> · {{ formatDate(row.period_from) }} – {{ formatDate(row.period_to) }}</span>
                                <span class="font-medium tabular-nums">{{ money(row.total_minor, row.currency) }}</span>
                                <AppBadge :tone="runTone(row.status)" dot>{{ t(`trade_schemes.run_status.${row.status}`) }}</AppBadge>
                            </RouterLink>
                        </li>
                    </ul>
                </section>
            </div>
        </template>

        <CommissionPlanDialog :open="editing" :api="ts" :plan="plan" @close="editing = false" @saved="saved" />
        <RunDialog :open="running" :api="ts" :plan="plan" @close="running = false" @saved="ran" />
    </PageFrame>
</template>
