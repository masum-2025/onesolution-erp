<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CheckCircle2, FileCheck2, HandCoins, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import { claimTone, money } from '../lib';
import { useSteps } from '../steps';

/**
 * Claims owed to dealers (cash-back of an ended scheme, commission of an
 * approved run), only for the dealers the person looks after, by status and
 * kind (or one run or scheme, from its page). Someone other than who made
 * a claim approves it or sends it back; someone other than the approver
 * settles it as a draft credit note for the accountant to post.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const STATUSES = ['pending', 'approved', 'settled', 'rejected'];
const KINDS = ['cash_back', 'commission'];
const status = ref(route.query.status ?? (route.query.run_id || route.query.scheme_id ? '' : 'pending'));
const kind = ref(route.query.kind ?? '');
const runId = ref(route.query.run_id ?? '');
const schemeId = ref(route.query.scheme_id ?? '');
const page = ref(Number(route.query.page) || 1);
const filters = () => ({
    ...(status.value ? { status: status.value } : {}), ...(kind.value ? { kind: kind.value } : {}),
    ...(runId.value ? { run_id: runId.value } : {}), ...(schemeId.value ? { scheme_id: schemeId.value } : {}),
});
const list = useResource(() => ts.claims({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const total = computed(() => rows.value.reduce((sum, row) => sum + row.amount_minor, 0));
watch([status, kind], () => { page.value = 1; reload(); });
function reload() {
    router.replace({ query: { ...filters(), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}
function showAll() {
    runId.value = '';
    schemeId.value = '';
    page.value = 1;
    reload();
}
const STEP_ICONS = { approve: CheckCircle2, reject: Undo2, settle: FileCheck2 };
const stepsOf = (row) => ['approve', 'reject', 'settle'].filter((name) => row.can?.[name]);
const { step, isBusy } = useSteps('claim_steps', ts.claimStep, () => list.reload());
const fromText = (row) => (row.kind === 'cash_back' ? `${row.scheme_name ?? '—'} (${row.scheme_number ?? '—'})` : t('trade_schemes.claims.from_run', { number: row.run_number ?? '—' }));

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.claims',
    columns: [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'dealer_name', label: t('trade_schemes.fields.dealer') },
        { key: 'kind', label: t('trade_schemes.fields.kind'), value: (row) => t(`trade_schemes.claim_kinds.${row.kind}`) },
        { key: 'from', label: t('trade_schemes.claims.from'), value: fromText },
        { key: 'amount_minor', label: t('trade_schemes.fields.amount'), value: (row) => money(row.amount_minor, row.currency) },
        { key: 'created_at', label: t('trade_schemes.claims.made_on'), value: (row) => formatDate(row.created_at) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.claim_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.claims" :title="t('trade_schemes.claims.title')" :description="t('trade_schemes.claims.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: HandCoins, title: t('trade_schemes.claims.none'), text: t('trade_schemes.claims.none_text') }">
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('trade_schemes.fields.status')">
                    <option value="">{{ t('trade_schemes.common.any_status') }}</option>
                    <option v-for="value in STATUSES" :key="value" :value="value">{{ t(`trade_schemes.claim_status.${value}`) }}</option>
                </select>
                <select v-model="kind" class="field-input w-auto" :aria-label="t('trade_schemes.fields.kind')">
                    <option value="">{{ t('trade_schemes.common.any_kind') }}</option>
                    <option v-for="value in KINDS" :key="value" :value="value">{{ t(`trade_schemes.claim_kinds.${value}`) }}</option>
                </select>
                <span v-if="runId || schemeId" class="flex items-center gap-2 text-[13px] text-muted">
                    {{ t(runId ? 'trade_schemes.claims.one_run' : 'trade_schemes.claims.one_scheme') }}
                    <AppButton variant="ghost" size="sm" @click="showAll">{{ t('trade_schemes.claims.show_all') }}</AppButton>
                </span>
                <span v-if="rows.length" class="ms-auto text-[13px] text-muted">{{ t('trade_schemes.claims.page_total', { amount: money(total, rows[0].currency) }) }}</span>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ row.dealer_name ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.dealer_number }}</span></span>
                        <span class="block text-[12.5px] text-muted">
                            <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.claim_kinds.${row.kind}`) }} ·
                            <RouterLink v-if="row.scheme_id" :to="{ name: 'trade-schemes-scheme', params: { id: row.scheme_id } }" class="text-brand hover:underline">{{ fromText(row) }}</RouterLink>
                            <RouterLink v-else-if="row.run_id" :to="{ name: 'trade-schemes-run', params: { id: row.run_id } }" class="text-brand hover:underline">{{ fromText(row) }}</RouterLink>
                            · {{ formatDate(row.created_at) }}
                        </span>
                        <span v-if="row.status === 'rejected' && row.status_reason" class="block text-[12.5px] text-bad">{{ t('trade_schemes.scheme.sent_back', { reason: row.status_reason }) }}</span>
                        <span v-else-if="row.status === 'settled'" class="block text-[12.5px] text-muted">{{ t('trade_schemes.claims.settled_text', { date: formatDate(row.settled_at), name: row.settled_by ?? '—' }) }}</span>
                        <span v-else-if="row.status === 'approved' && !row.can?.settle && row.approved_by" class="block text-[12.5px] text-muted">{{ t('trade_schemes.claims.approved_text', { name: row.approved_by }) }}</span>
                    </span>
                    <span class="font-medium tabular-nums">{{ money(row.amount_minor, row.currency) }}</span>
                    <AppBadge :tone="claimTone(row.status)" dot>{{ t(`trade_schemes.claim_status.${row.status}`) }}</AppBadge>
                    <span v-if="stepsOf(row).length" class="flex basis-full flex-wrap justify-end gap-2 sm:basis-auto print:hidden">
                        <AppButton v-for="name in stepsOf(row)" :key="name" size="sm" :variant="name === 'reject' ? 'ghost' : 'secondary'" :icon="STEP_ICONS[name]" :loading="isBusy(row, name)"
                                   @click="step(name, row, `${row.number} · ${row.dealer_name ?? ''}`)">{{ t(`trade_schemes.claim_steps.${name}`) }}</AppButton>
                    </span>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
    </PageFrame>
</template>
