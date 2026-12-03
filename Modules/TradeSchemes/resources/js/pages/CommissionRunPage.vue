<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, CheckCircle2, Send, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import { money, percent, runTone } from '../lib';
import { useSteps } from '../steps';

/**
 * One commission run: its plan and period, and a line per dealer (the
 * dealers the person looks after) with what it counts (invoiced sales or
 * collections), how much of the target it reached, the rate and the
 * commission. Who worked it out sends it; someone else approves it (a claim
 * per dealer is made) or sends it back with a reason.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => ts.run(route.params.id));
const run = computed(() => resource.data.value?.data ?? null);
const allowed = computed(() => run.value?.can ?? {});
const STEP_ORDER = ['submit', 'approve', 'reject'];
const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2 };
const steps = computed(() => STEP_ORDER.filter((name) => allowed.value[name]));
const { step, isBusy } = useSteps('run_steps', ts.runStep, () => resource.reload());
// A plan without a target has no "reached" (one flat rate).
const reached = (line) => (line.target_amount === null || line.target_amount === undefined ? '—' : percent(line.achievement_bp));

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.commission_run',
    columns: [
        { key: 'dealer_number', label: t('trade_schemes.fields.dealer_number') },
        { key: 'dealer_name', label: t('trade_schemes.fields.dealer') },
        { key: 'base_minor', label: t(`trade_schemes.run.base_${run.value?.basis ?? 'invoice'}`), value: (row) => money(row.base_minor, run.value?.currency) },
        { key: 'achievement_bp', label: t('trade_schemes.fields.reached'), value: reached },
        { key: 'rate_bp', label: t('trade_schemes.fields.rate'), value: (row) => percent(row.rate_bp) },
        { key: 'amount_minor', label: t('trade_schemes.fields.commission'), value: (row) => money(row.amount_minor, run.value?.currency) },
    ],
    rows: run.value?.lines ?? [],
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.run" :title="run ? t('trade_schemes.run.title_of', { number: run.number }) : t('trade_schemes.run.title')" :description="run ? `${run.plan_name ?? '—'} · ${formatDate(run.period_from)} – ${formatDate(run.period_to)}` : ''"
               width="xl" :resource="resource" :export="exported">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'trade-schemes-commission', query: { tab: 'runs' } }">{{ t('trade_schemes.commission.title') }}</AppButton>
        </template>

        <template v-if="run">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="runTone(run.status)" dot>{{ t(`trade_schemes.run_status.${run.status}`) }}</AppBadge>
                    <span class="text-[12.5px] text-muted">{{ t(`trade_schemes.commission_bases.${run.basis}`) }}</span>
                    <RouterLink :to="{ name: 'trade-schemes-plan', params: { id: run.plan_id } }" class="text-[12.5px] text-brand hover:underline">{{ run.plan_number }}</RouterLink>
                </div>
                <p v-if="run.status_reason && run.status === 'rejected'" class="mb-3 rounded-md bg-bad-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.sent_back', { reason: run.status_reason }) }}</p>
                <p v-if="run.status === 'pending' && !allowed.approve" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('trade_schemes.scheme.waiting') }}</p>
                <p v-if="run.status === 'approved'" class="mb-3 rounded-md bg-ok-soft px-3 py-2 text-[13px]">
                    {{ t('trade_schemes.run.claims_made') }} <RouterLink :to="{ name: 'trade-schemes-claims', query: { run_id: run.id } }" class="font-medium text-brand hover:underline">{{ t('trade_schemes.run.see_claims') }}</RouterLink>
                </p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('trade_schemes.fields.commission') }}</dt><dd class="text-[20px] font-semibold tabular-nums">{{ money(run.total_minor, run.currency) }}</dd></div>
                    <div v-if="run.created_by"><dt class="text-muted">{{ t('trade_schemes.run.worked_out_by') }}</dt><dd>{{ run.created_by }}</dd></div>
                    <div v-if="run.approved_by"><dt class="text-muted">{{ t('trade_schemes.fields.approved_by') }}</dt><dd>{{ run.approved_by }} · {{ formatDate(run.approved_at) }}</dd></div>
                </dl>
                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="name === 'reject' ? 'secondary' : 'primary'" :icon="STEP_ICONS[name]" :loading="isBusy(run, name)" @click="step(name, run, run.number)">{{ t(`trade_schemes.run_steps.${name}`) }}</AppButton>
                </div>
            </section>

            <section class="card overflow-x-auto">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.run.lines') }}</h2>
                <p v-if="!run.lines.length" class="px-5 py-4 text-[13px] text-muted">{{ t('trade_schemes.run.no_lines') }}</p>
                <table v-else class="w-full text-[13.5px]">
                    <thead class="text-[12.5px] text-muted">
                        <tr class="border-b border-line">
                            <th class="px-5 py-2 text-start font-medium">{{ t('trade_schemes.fields.dealer') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t(`trade_schemes.run.base_${run.basis}`) }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('trade_schemes.fields.reached') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('trade_schemes.fields.rate') }}</th>
                            <th class="px-5 py-2 text-end font-medium">{{ t('trade_schemes.fields.commission') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="line in run.lines" :key="line.dealer_id">
                            <td class="px-5 py-2.5">{{ line.dealer_name ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.dealer_number }}</span></td>
                            <td class="px-3 py-2.5 text-end tabular-nums">{{ money(line.base_minor, run.currency) }}</td>
                            <td class="px-3 py-2.5 text-end tabular-nums">{{ reached(line) }}</td>
                            <td class="px-3 py-2.5 text-end tabular-nums">{{ percent(line.rate_bp) }}</td>
                            <td class="px-5 py-2.5 text-end font-medium tabular-nums">{{ money(line.amount_minor, run.currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>
    </PageFrame>
</template>
