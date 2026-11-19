<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CalendarClock, ChevronLeft, ChevronRight, Plus } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, DateInput, PageFrame, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { planningApi } from '../api';
import PlanDialog from '../components/PlanDialog.vue';
import { addDays, day, dayHead, loadTone, statusTone } from '../lib';

/**
 * The plan board: each active line by day between two dates — the day's
 * load (with its percent, never colour alone), and the plans on it. A draft
 * plan is dragged to another line or day (the server works the line out
 * again and refuses to push a firm plan); a free cell starts a new plan
 * there. On a phone: each line's plans as a list.
 */
const pp = planningApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayPlan = can('production_planning.plan');
const from = ref(route.query.from ?? '');
const span = ref(Number(route.query.weeks ?? 2));
const board = useResource(() => pp.board(from.value ? { from: from.value, to: addDays(from.value, span.value * 7 - 1) } : {}));
const lookups = useResource(() => pp.lookups());
const unplanned = useResource(() => (mayPlan ? pp.unplanned() : Promise.resolve({ data: [] })));

watch(() => board.data.value?.meta?.from, (value) => {
    if (value && !from.value) from.value = value;
});
watch([from, span], () => {
    router.replace({ query: { ...(from.value ? { from: from.value } : {}), weeks: span.value } });
    board.reload();
});

const lines = computed(() => board.data.value?.data?.lines ?? []);
const plans = computed(() => board.data.value?.data?.plans ?? []);
const days = computed(() => lines.value[0]?.days.map((cell) => cell.day) ?? []);
const today = computed(() => board.data.value?.meta?.today ?? '');
const spans = computed(() => [2, 4, 8].map((weeks) => ({ value: weeks, label: t('production_planning.board.weeks', { count: weeks }) })));

/** Plans of a line on a day, in queue order, with that day's target. */
function plansOn(lineId, date) {
    return plans.value.filter((plan) => plan.line_id === lineId)
        .map((plan) => ({ plan, target: plan.days.find((row) => row.day === date)?.target ?? null }))
        .filter((row) => row.target !== null);
}
function linePlans(lineId) {
    return plans.value.filter((plan) => plan.line_id === lineId);
}
function shift(weeks) {
    from.value = addDays(from.value || today.value, weeks * 7);
}
const cellTone = { none: 'bg-surface-2 text-muted', free: '', busy: 'bg-ok/10', full: 'bg-warn/15', over: 'bg-bad/15' };

// New plan from a free cell, or from the button.
const adding = ref(false);
const preset = ref({ line: '', date: '' });
function addAt(lineId = '', date = '') {
    if (!mayPlan) return;
    preset.value = { line: lineId, date };
    adding.value = true;
}
function saved() {
    adding.value = false;
    board.reload();
    unplanned.reload();
}

// Drag a draft plan to another line or day.
const dragging = ref(null);
function dragStart(event, plan) {
    if (!plan.can.edit) return;
    dragging.value = plan;
    event.dataTransfer.effectAllowed = 'move';
}
async function drop(lineId, date) {
    const plan = dragging.value;
    dragging.value = null;
    if (!plan || (plan.line_id === lineId && plan.start_on === date)) return;
    try {
        await pp.updatePlan(plan.id, { base_version: plan.version, line_id: lineId, earliest_on: date });
        toast.success(t('production_planning.board.moved', { number: plan.number }));
    } catch (error) {
        toast.error(error.message);
    }
    board.reload();
}

const exported = computed(() => ({
    module: 'production_planning',
    page: 'production_planning.board',
    columns: [
        { key: 'line_code', label: t('production_planning.fields.line') },
        { key: 'number', label: t('production_planning.fields.number') },
        { key: 'order_number', label: t('production_planning.fields.order') },
        { key: 'style_code', label: t('production_planning.fields.style') },
        { key: 'quantity', label: t('production_planning.fields.quantity'), type: 'number' },
        { key: 'start_on', label: t('production_planning.fields.start_on'), type: 'date' },
        { key: 'end_on', label: t('production_planning.fields.end_on'), type: 'date' },
        { key: 'ship_on', label: t('production_planning.fields.ship_on'), type: 'date' },
        { key: 'status', label: t('production_planning.fields.status'), value: (row) => t(`production_planning.status.${row.status}`) },
        { key: 'ship_state', label: t('production_planning.fields.ship_state'), value: (row) => t(`production_planning.ship_state.${row.ship_state}`) },
    ],
    rows: plans.value,
}));
</script>

<template>
    <PageFrame guide="production_planning.guide.board" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="t('production_planning.board.title')" :description="t('production_planning.board.text')" width="full" :export="exported" :resource="board"
               :empty="{ when: !lines.length, icon: CalendarClock, title: t('production_planning.board.empty'), text: t('production_planning.board.empty_text') }">
        <template #actions>
            <AppButton v-if="mayPlan" variant="primary" :icon="Plus" @click="addAt()">{{ t('production_planning.plan.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <AppButton variant="ghost" size="icon" :icon="ChevronLeft" :aria-label="t('production_planning.board.earlier')" @click="shift(-1)" />
                <DateInput v-model="from" class="w-auto" :aria-label="t('production_planning.board.from')" />
                <AppButton variant="ghost" size="icon" :icon="ChevronRight" :aria-label="t('production_planning.board.later')" @click="shift(1)" />
                <AppButton variant="ghost" @click="from = today">{{ t('production_planning.board.today') }}</AppButton>
                <AppSegmented v-model="span" :options="spans" :label="t('production_planning.board.span')" />
            </div>
            <p class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-[12.5px] text-muted print:hidden">
                <span><span class="me-1 inline-block size-3 rounded-sm border border-line align-middle" />{{ t('production_planning.board.legend_free') }}</span>
                <span><span class="me-1 inline-block size-3 rounded-sm bg-ok/30 align-middle" />{{ t('production_planning.board.legend_busy') }}</span>
                <span><span class="me-1 inline-block size-3 rounded-sm bg-warn/40 align-middle" />{{ t('production_planning.board.legend_full') }}</span>
                <span><span class="me-1 inline-block size-3 rounded-sm bg-surface-2 align-middle" />{{ t('production_planning.board.legend_off') }}</span>
            </p>
        </template>

        <!-- Wide screens: lines × days. -->
        <section class="card hidden overflow-x-auto md:block">
            <table class="w-full border-collapse text-[12.5px]">
                <thead>
                    <tr>
                        <th class="sticky start-0 z-10 min-w-[8rem] border-b border-line bg-surface px-3 py-2 text-start font-semibold">{{ t('production_planning.fields.line') }}</th>
                        <th v-for="date in days" :key="date" class="min-w-[6.5rem] border-b border-s border-line px-2 py-2 text-start font-medium" :class="date === today ? 'text-brand' : 'text-muted'">{{ dayHead(date) }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="line in lines" :key="line.id">
                        <th class="sticky start-0 z-10 border-b border-line bg-surface px-3 py-2 text-start align-top">
                            <span class="block font-semibold">{{ line.code }}</span>
                            <span class="block font-normal text-muted">{{ line.name }}</span>
                        </th>
                        <td v-for="cell in line.days" :key="cell.day" class="h-20 border-b border-s border-line p-1 align-top" :class="cellTone[loadTone(cell.load_bp)]"
                            @dragover.prevent @drop.prevent="drop(line.id, cell.day)" @dblclick="addAt(line.id, cell.day)">
                            <span class="tabular block text-end text-[11px] text-muted">{{ cell.load_bp === null ? t('production_planning.board.off') : `${Math.round(cell.load_bp / 100)}%` }}</span>
                            <RouterLink v-for="row in plansOn(line.id, cell.day)" :key="row.plan.id" :to="{ name: 'production-planning-plan', params: { id: row.plan.id } }"
                                        :draggable="row.plan.can.edit" class="mt-0.5 block truncate rounded px-1 py-0.5 text-[11.5px] ring-1"
                                        :class="row.plan.ship_state === 'late' ? 'bg-bad/15 ring-bad' : (row.plan.status === 'firm' ? 'bg-brand/15 ring-brand' : 'bg-surface ring-line')"
                                        :title="`${row.plan.number} · ${row.plan.order_number} · ${row.plan.style_code}`" @dragstart="dragStart($event, row.plan)">
                                {{ row.plan.order_number }} · <span class="tabular">{{ row.target }}</span>
                            </RouterLink>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Phones: each line's plans as a list. -->
        <div class="space-y-4 md:hidden">
            <section v-for="line in lines" :key="line.id" class="card">
                <h2 class="border-b border-line px-4 py-3 text-[14px] font-semibold">{{ line.code }} · {{ line.name }}</h2>
                <p v-if="!linePlans(line.id).length" class="px-4 py-3 text-[13px] text-muted">{{ t('production_planning.board.line_free') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="plan in linePlans(line.id)" :key="plan.id">
                        <RouterLink :to="{ name: 'production-planning-plan', params: { id: plan.id } }" class="flex flex-wrap items-center gap-2 px-4 py-3 hover:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ plan.order_number }} · {{ plan.style_code }}</span>
                                <span class="block text-[12.5px] text-muted">{{ day(plan.start_on) }} – {{ day(plan.end_on) }} · {{ t('production_planning.plans.pieces', { count: plan.quantity }) }}</span>
                            </span>
                            <AppBadge :tone="statusTone(plan.ship_state)" dot>{{ t(`production_planning.ship_state.${plan.ship_state}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </div>
        <p v-if="mayPlan" class="mt-3 hidden text-[12.5px] text-muted md:block print:hidden">{{ t('production_planning.board.drag_hint') }}</p>

        <PlanDialog :open="adding" :api="pp" :look="lookups.data.value?.data ?? null" :orders="unplanned.data.value?.data ?? []"
                    :line-id="preset.line" :earliest-on="preset.date" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
