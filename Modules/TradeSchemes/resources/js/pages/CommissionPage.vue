<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Percent, Plus } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import CommissionPlanDialog from '../components/CommissionPlanDialog.vue';
import { money, runTone, targetTone } from '../lib';

/**
 * Dealer commission: the plans (on invoiced sales or collections, by a
 * target's slabs or one flat rate) and the runs worked out for a finished
 * period, each by status. A run is approved by someone other than who
 * worked it out and becomes a claim per dealer.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('trade_schemes.edit');
const PLAN_STATUSES = ['draft', 'pending', 'active', 'rejected', 'ended'];
const RUN_STATUSES = ['draft', 'pending', 'approved', 'rejected'];
const tab = ref(route.query.tab === 'runs' ? 'runs' : 'plans');
const status = ref(route.query.status ?? '');
const page = ref(Number(route.query.page) || 1);
const tabs = computed(() => [{ key: 'plans', label: t('trade_schemes.commission.plans_tab') }, { key: 'runs', label: t('trade_schemes.commission.runs_tab') }]);
const filters = () => (status.value ? { status: status.value } : {});
const list = useResource(() => (tab.value === 'runs' ? ts.runs : ts.plans)({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
watch(tab, () => { status.value = ''; page.value = 1; reload(); });
watch(status, () => { page.value = 1; reload(); });
function reload() {
    router.replace({ query: { ...(tab.value === 'runs' ? { tab: 'runs' } : {}), ...filters(), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}
const forText = (row) => (row.target_number ? t('trade_schemes.commission.by_target', { target: row.target_number })
    : ([row.tier_name, row.territory_name].filter(Boolean).join(' · ') || t('trade_schemes.for.all')));

const creating = ref(false);
function saved(data) {
    creating.value = false;
    router.push({ name: 'trade-schemes-plan', params: { id: data.id } });
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: tab.value === 'runs' ? 'trade_schemes.commission_runs' : 'trade_schemes.commission_plans',
    columns: tab.value === 'runs' ? [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'plan_name', label: t('trade_schemes.fields.plan') },
        { key: 'period_from', label: t('trade_schemes.fields.period_from'), value: (row) => formatDate(row.period_from) },
        { key: 'period_to', label: t('trade_schemes.fields.period_to'), value: (row) => formatDate(row.period_to) },
        { key: 'total_minor', label: t('trade_schemes.fields.commission'), value: (row) => money(row.total_minor, row.currency) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.run_status.${row.status}`) },
    ] : [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'name', label: t('trade_schemes.fields.name') },
        { key: 'basis', label: t('trade_schemes.fields.commission_basis'), value: (row) => t(`trade_schemes.commission_bases.${row.basis}`) },
        { key: 'for', label: t('trade_schemes.fields.for'), value: forText },
        { key: 'starts_on', label: t('trade_schemes.fields.starts_on'), value: (row) => formatDate(row.starts_on) },
        { key: 'ends_on', label: t('trade_schemes.fields.ends_on'), value: (row) => formatDate(row.ends_on) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.plan_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.commission" :title="t('trade_schemes.commission.title')" :description="t('trade_schemes.commission.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Percent, title: t(tab === 'runs' ? 'trade_schemes.commission.no_runs' : 'trade_schemes.commission.no_plans'), text: t(tab === 'runs' ? 'trade_schemes.commission.no_runs_text' : 'trade_schemes.commission.no_plans_text') }">
        <template #actions>
            <AppButton v-if="mayEdit && tab === 'plans'" variant="primary" :icon="Plus" @click="creating = true">{{ t('trade_schemes.commission.new_plan') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <AppTabs v-model="tab" :tabs="tabs" :label="t('trade_schemes.commission.title')" class="flex-1" />
                <select v-model="status" class="field-input w-auto" :aria-label="t('trade_schemes.fields.status')">
                    <option value="">{{ t('trade_schemes.common.any_status') }}</option>
                    <option v-for="value in tab === 'runs' ? RUN_STATUSES : PLAN_STATUSES" :key="value" :value="value">{{ t(`trade_schemes.${tab === 'runs' ? 'run_status' : 'plan_status'}.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul v-if="tab === 'plans'" class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'trade-schemes-plan', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.commission_bases.${row.basis}`) }} · {{ forText(row) }} · {{ formatDate(row.starts_on) }} – {{ formatDate(row.ends_on) }}</span>
                        </span>
                        <AppBadge :tone="targetTone(row.status)" dot>{{ t(`trade_schemes.plan_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'trade-schemes-run', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.plan_name ?? '—' }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.commission_bases.${row.basis}`) }} · {{ formatDate(row.period_from) }} – {{ formatDate(row.period_to) }}</span>
                        </span>
                        <span class="font-medium tabular-nums">{{ money(row.total_minor, row.currency) }}</span>
                        <AppBadge :tone="runTone(row.status)" dot>{{ t(`trade_schemes.run_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
        <CommissionPlanDialog :open="creating" :api="ts" @close="creating = false" @saved="saved" />
    </PageFrame>
</template>
