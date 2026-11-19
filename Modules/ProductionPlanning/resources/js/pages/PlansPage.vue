<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ClipboardList, Plus } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { planningApi } from '../api';
import PlanDialog from '../components/PlanDialog.vue';
import { day, PLAN_STATUSES, statusTone } from '../lib';

/**
 * Plans of the unit and below in queue order per line (by status and line),
 * the plans late or tight for shipping, and the orders still to plan (a
 * plan made from any of them).
 */
const pp = planningApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayPlan = can('production_planning.plan');
const view = ref(route.query.late ? 'late' : (route.query.view === 'unplanned' ? 'unplanned' : 'all'));
const status = ref(route.query.status ?? '');
const lineId = ref(route.query.line ?? '');
const list = useResource(() => {
    if (view.value === 'late') return pp.late();
    if (view.value === 'unplanned') return pp.unplanned();
    return pp.plans({ ...(status.value ? { status: status.value } : {}), ...(lineId.value ? { line_id: lineId.value } : {}) });
});
const lookups = useResource(() => pp.lookups());
const unplanned = useResource(() => (mayPlan ? pp.unplanned() : Promise.resolve({ data: [] })));
watch([view, status, lineId], () => {
    router.replace({ query: {
        ...(view.value === 'late' ? { late: 1 } : {}), ...(view.value === 'unplanned' ? { view: 'unplanned' } : {}),
        ...(view.value === 'all' && status.value ? { status: status.value } : {}), ...(view.value === 'all' && lineId.value ? { line: lineId.value } : {}),
    } });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);
const views = computed(() => [
    { value: 'all', label: t('production_planning.plans.all') },
    { value: 'late', label: t('production_planning.plans.late_view') },
    { value: 'unplanned', label: t('production_planning.plans.unplanned_view') },
]);

const adding = ref(false);
const orderId = ref('');
function plan(id = '') {
    orderId.value = id;
    adding.value = true;
}
function saved(row) {
    adding.value = false;
    router.push({ name: 'production-planning-plan', params: { id: row.id } });
}

const exported = computed(() => (view.value === 'unplanned'
    ? {
        module: 'production_planning',
        page: 'production_planning.unplanned',
        columns: [
            { key: 'number', label: t('production_planning.fields.order') },
            { key: 'style_code', label: t('production_planning.fields.style') },
            { key: 'pieces', label: t('production_planning.fields.order_pieces'), type: 'number' },
            { key: 'planned', label: t('production_planning.fields.planned'), type: 'number' },
            { key: 'open', label: t('production_planning.fields.open'), type: 'number' },
            { key: 'ship_on', label: t('production_planning.fields.ship_on'), type: 'date' },
        ],
        rows: rows.value,
    }
    : {
        module: 'production_planning',
        page: 'production_planning.plans',
        columns: [
            { key: 'number', label: t('production_planning.fields.number') },
            { key: 'line_code', label: t('production_planning.fields.line') },
            { key: 'order_number', label: t('production_planning.fields.order') },
            { key: 'style_code', label: t('production_planning.fields.style') },
            { key: 'quantity', label: t('production_planning.fields.quantity'), type: 'number' },
            { key: 'start_on', label: t('production_planning.fields.start_on'), type: 'date' },
            { key: 'end_on', label: t('production_planning.fields.end_on'), type: 'date' },
            { key: 'ship_on', label: t('production_planning.fields.ship_on'), type: 'date' },
            { key: 'status', label: t('production_planning.fields.status'), value: (row) => t(`production_planning.status.${row.status}`) },
            { key: 'ship_state', label: t('production_planning.fields.ship_state'), value: (row) => t(`production_planning.ship_state.${row.ship_state}`) },
        ],
        rows: rows.value,
    }));
</script>

<template>
    <PageFrame guide="production_planning.guide.plans" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="t('production_planning.plans.title')" :description="t('production_planning.plans.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: ClipboardList, title: t(`production_planning.plans.empty_${view}`), text: t('production_planning.plans.empty_text') }">
        <template #actions>
            <AppButton v-if="mayPlan" variant="primary" :icon="Plus" @click="plan()">{{ t('production_planning.plan.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <AppSegmented v-model="view" :options="views" :label="t('production_planning.plans.title')" />
                <template v-if="view === 'all'">
                    <select v-model="status" class="field-input w-auto" :aria-label="t('production_planning.fields.status')">
                        <option value="">{{ t('production_planning.common.any_status') }}</option>
                        <option v-for="value in PLAN_STATUSES" :key="value" :value="value">{{ t(`production_planning.status.${value}`) }}</option>
                    </select>
                    <select v-model="lineId" class="field-input w-auto" :aria-label="t('production_planning.fields.line')">
                        <option value="">{{ t('production_planning.common.any_line') }}</option>
                        <option v-for="line in lookups.data.value?.data?.lines ?? []" :key="line.id" :value="line.id">{{ line.code }}</option>
                    </select>
                </template>
            </div>
        </template>

        <section class="card">
            <ul v-if="view === 'unplanned'" class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ row.number }} · {{ row.style_code }}<template v-if="row.style_name"> · {{ row.style_name }}</template></span>
                        <span class="block text-[12.5px] text-muted">
                            {{ t('production_planning.plans.open_of', { open: row.open, pieces: row.pieces }) }} · {{ t('production_planning.plans.ships', { date: day(row.ship_on) }) }}
                        </span>
                    </span>
                    <AppButton v-if="mayPlan" variant="secondary" size="sm" :icon="Plus" @click="plan(row.id)">{{ t('production_planning.plans.plan_it') }}</AppButton>
                </li>
            </ul>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'production-planning-plan', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.line_code }} · {{ row.order_number }} · {{ row.style_code }}</span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('production_planning.plans.pieces', { count: row.quantity }) }}
                                · {{ day(row.start_on) }} – {{ day(row.end_on) }} · {{ t('production_planning.plans.ships', { date: day(row.ship_on) }) }}
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)">{{ t(`production_planning.status.${row.status}`) }}</AppBadge>
                        <AppBadge v-if="row.ship_state !== 'ok' && ['draft', 'firm'].includes(row.status)" :tone="statusTone(row.ship_state)" dot>{{ t(`production_planning.ship_state.${row.ship_state}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>

        <PlanDialog :open="adding" :api="pp" :look="lookups.data.value?.data ?? null" :orders="unplanned.data.value?.data ?? []" :order-id="orderId" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
