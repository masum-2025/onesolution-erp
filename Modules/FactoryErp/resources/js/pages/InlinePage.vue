<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { AlertTriangle, Ban, Minus, Plus, Save, TrafficCone } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { readPref, writePref } from '@/lib/storage';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import CapaHint from '../components/qc/CapaHint.vue';

/**
 * Inline checks (the traffic light), made for a tablet on the line: pick
 * the line, the order, the operator and/or the operation, tap a button per
 * defect found in the few pieces checked; the colour shows as you count
 * (from the company's limits, worked out again on the server). The board
 * shows the line's day: each operator's rounds as coloured boxes with a
 * letter and the defects (readable without colour); two reds in a row ask
 * for a corrective action. Written with factory_erp.qc (offline too); a
 * wrong round is voided with a reason.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const canCheck = computed(() => setup.can('qc'));

const lineId = ref(readPref('factory.inline.line', ''));
watch(lineId, (id) => writePref('factory.inline.line', id));
const state = reactive({ loading: true, error: null, items: [], board: [], limits: null, hrm: false, employees: [], types: [], lines: [], orders: [] });
async function load() {
    state.loading = true;
    state.error = null;
    try {
        const { data, meta } = await api.inlineChecks(lineId.value ? { line_id: lineId.value } : {});
        Object.assign(state, { items: data, board: meta.board ?? [], limits: meta.limits, hrm: meta.hrm, employees: meta.employees, types: meta.defect_types, lines: meta.lines, orders: meta.orders });
        if (!state.lines.some((line) => line.id === lineId.value) && state.lines.length) {
            lineId.value = state.lines[0].id;
            return load();
        }
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
load();
watch(lineId, (id, old) => { if (old && id !== old) load(); });

const openOrders = computed(() => state.orders.filter((order) => order.status === 'in_production'));
const form = reactive({ orderId: '', employeeId: '', operationId: '', checked: '', note: '' });
watch(openOrders, (orders) => { if (!orders.some((order) => order.id === form.orderId)) form.orderId = orders[0]?.id ?? ''; });
const operations = computed(() => state.orders.find((order) => order.id === form.orderId)?.operations ?? []);
watch(operations, (list) => { if (!list.some((operation) => operation.id === form.operationId)) form.operationId = ''; });

const counts = ref({});
const bump = (id, by) => { counts.value = { ...counts.value, [id]: Math.max(0, (counts.value[id] ?? 0) + by) }; };
const defects = computed(() => Object.values(counts.value).reduce((sum, count) => sum + count, 0));
const colourOf = (found) => (!state.limits ? 'green' : found >= state.limits.red_at ? 'red' : found >= state.limits.yellow_at ? 'yellow' : 'green');
const liveColour = computed(() => colourOf(defects.value));
const checked = computed(() => {
    const value = Number(String(form.checked).trim());
    return form.checked === '' ? null : Number.isInteger(value) && value > 0 ? value : NaN;
});
const ready = computed(() => canCheck.value && lineId.value && form.orderId && !Number.isNaN(checked.value));

const look = {
    green: { box: 'bg-ok-soft text-ok border-ok/40', letter: 'G' },
    yellow: { box: 'bg-warn-soft text-warn border-warn/40', letter: 'Y' },
    red: { box: 'bg-bad-soft text-bad border-bad/40', letter: 'R' },
};
const tone = { green: 'ok', yellow: 'warn', red: 'bad' };

const saving = ref(false);
const capaHint = ref(null);
let opId = newOpId();
function reset() {
    counts.value = {};
    Object.assign(form, { checked: '', note: '' });
    opId = newOpId();
}
async function save() {
    saving.value = true;
    const body = {
        line_id: lineId.value, order_id: form.orderId, op_id: opId,
        ...(form.employeeId ? { employee_id: form.employeeId } : {}),
        ...(form.operationId ? { operation_id: form.operationId } : {}),
        ...(checked.value ? { checked: checked.value } : {}),
        defects: Object.entries(counts.value).filter(([, count]) => count > 0).map(([id, count]) => ({ defect_type_id: id, count })),
        ...(form.note.trim() ? { note: form.note.trim() } : {}),
    };
    try {
        const { data, meta } = await api.createInlineCheck(body);
        const lineCode = state.lines.find((line) => line.id === data.line_id)?.code ?? '';
        capaHint.value = meta?.capa ? { hint: meta.capa, source: { kind: 'inline', id: data.id,
            title: t('factory_erp.capas.suggest_inline', { line: lineCode, who: who(data) }),
            problem: t('factory_erp.capas.suggest_inline_problem', { defects: data.defects, checked: data.checked, round: data.round }) } } : null;
        toast.success(t(`factory_erp.inline.saved_${data.colour}`, { round: formatNumber(data.round) }));
        reset();
        await load();
    } catch (error) {
        if (error.code === 'network') {
            if (!offline.enabled) {
                toast.error(t('factory_erp.output.offline_off'));
            } else {
                const { op_id: _drop, ...data } = body;
                await enqueueOffline('factory_erp.inline_check', 'create', data);
                toast.success(t('factory_erp.output.kept_offline'));
                reset();
            }
            return;
        }
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

const employeeName = (id) => state.employees.find((employee) => employee.id === id)?.name ?? null;
const operationName = (id) => state.orders.flatMap((order) => order.operations).find((operation) => operation.id === id)?.name ?? null;
const who = (row) => [employeeName(row.employee_id), operationName(row.operation_id)].filter(Boolean).join(' · ') || t('factory_erp.inline.whole_line');
const typeName = (id) => state.types.find((type) => type.id === id)?.name ?? '—';
const orderNumber = (id) => state.orders.find((order) => order.id === id)?.number ?? '—';
const rounds = computed(() => Math.max(0, ...state.board.flatMap((row) => row.rounds.map((round) => round.round))));
const cell = (row, round) => row.rounds.filter((item) => item.round === round).at(-1) ?? null;
const sourceText = (source) => (source?.name ? t('factory_erp.inline.from', { name: source.name }) : t('factory_erp.inline.from_default'));

const voiding = ref(null);
const reason = ref('');
async function voidCheck() {
    saving.value = true;
    try {
        await api.voidInlineCheck(voiding.value.id, { base_version: voiding.value.version, reason: reason.value.trim() });
        toast.success(t('factory_erp.qc.voided'));
        voiding.value = null;
        await load();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
    } finally {
        saving.value = false;
    }
}

const exported = computed(() => (state.items.length ? {
    module: 'factory_erp',
    page: 'factory_erp.inline',
    columns: [
        { key: 'round', label: t('factory_erp.inline.round'), type: 'number' },
        { key: 'who', label: t('factory_erp.inline.operator'), value: (item) => who(item) },
        { key: 'order', label: t('factory_erp.export.number'), value: (item) => orderNumber(item.order_id) },
        { key: 'checked', label: t('factory_erp.export.checked'), type: 'number' },
        { key: 'defects', label: t('factory_erp.qc.defects'), type: 'number' },
        { key: 'colour', label: t('factory_erp.inline.colour'), value: (item) => t(`factory_erp.inline.colours.${item.colour}`) },
        { key: 'by_type', label: t('factory_erp.export.by_type'), value: (item) => item.by_type.map((row) => `${typeName(row.defect_type_id)} ${row.count}`).join(', ') },
        { key: 'voided', label: t('factory_erp.cutting.void_badge'), value: (item) => (item.voided_at ? item.void_reason ?? '' : '') },
    ],
    rows: state.items,
} : null));
</script>

<template>
    <PageFrame guide="factory_erp.guide.inline" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.inline.title')" :description="t('factory_erp.inline.text')" width="md" :export="exported">
        <SkeletonRows v-if="state.loading && !state.lines.length" :rows="6" />
        <ErrorState v-else-if="state.error" :error="state.error" @retry="load()" />
        <section v-else-if="!state.lines.length || !openOrders.length" class="card">
            <EmptyState :icon="TrafficCone" :title="t('factory_erp.output.no_orders_title')" :text="t('factory_erp.output.no_orders_text')" />
        </section>
        <template v-else>
            <section class="card mb-5 p-4">
                <div class="grid grid-cols-2 gap-3">
                    <AppField v-slot="{ id }" :label="t('factory_erp.output.line')">
                        <select :id="id" v-model="lineId" class="field-input h-12 text-[15px]">
                            <option v-for="line in state.lines" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.output.order')">
                        <select :id="id" v-model="form.orderId" class="field-input h-12 text-[15px]">
                            <option v-for="order in openOrders" :key="order.id" :value="order.id">{{ order.number }} · {{ order.style_code }}</option>
                        </select>
                    </AppField>
                </div>
                <p v-if="state.limits" class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-muted">
                    <span :title="sourceText(state.limits.sources.sample)">{{ t('factory_erp.inline.limit_sample', { count: formatNumber(state.limits.sample) }) }}</span>
                    <span :title="sourceText(state.limits.sources.yellow_at)">{{ t('factory_erp.inline.limit_yellow', { count: formatNumber(state.limits.yellow_at) }) }}</span>
                    <span :title="sourceText(state.limits.sources.red_at)">{{ t('factory_erp.inline.limit_red', { count: formatNumber(state.limits.red_at) }) }}</span>
                    <span>· {{ sourceText(state.limits.sources.red_at) }}</span>
                </p>
            </section>

            <CapaHint v-if="capaHint" class="mb-5" :hint="capaHint.hint" :source="capaHint.source" />
            <section v-if="canCheck" class="card mb-5 p-4">
                <h2 class="mb-3 text-[14px] font-semibold text-fg">{{ t('factory_erp.inline.new') }}</h2>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <AppField v-if="state.hrm" v-slot="{ id }" :label="t('factory_erp.inline.operator')">
                        <select :id="id" v-model="form.employeeId" class="field-input h-12 text-[15px]">
                            <option value="">—</option>
                            <option v-for="employee in state.employees" :key="employee.id" :value="employee.id">{{ employee.code }} · {{ employee.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.inline.operation')">
                        <select :id="id" v-model="form.operationId" class="field-input h-12 text-[15px]">
                            <option value="">—</option>
                            <option v-for="operation in operations" :key="operation.id" :value="operation.id">{{ operation.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" class="col-span-2 sm:col-span-1" :label="t('factory_erp.qc.checked')" :error="Number.isNaN(checked) ? t('factory_erp.inline.checked_bad') : null">
                        <input :id="id" v-model="form.checked" inputmode="numeric" class="field-input tabular h-12 text-center text-[18px] font-semibold" :placeholder="formatNumber(state.limits?.sample ?? 7)" />
                    </AppField>
                </div>

                <h3 class="mt-4 mb-2 text-[13px] font-semibold text-fg">{{ t('factory_erp.qc.defects') }}</h3>
                <ul class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <li v-for="type in state.types" :key="type.id" class="flex items-center gap-2 rounded-xl border p-2" :class="counts[type.id] ? 'border-bad bg-bad-soft/40' : 'border-line'">
                        <button type="button" class="min-h-12 min-w-0 flex-1 rounded-lg px-2 text-start text-[14px] font-medium text-fg" :aria-label="t('factory_erp.qc.add_one', { defect: type.name })" @click="bump(type.id, 1)">{{ type.name }}</button>
                        <AppButton size="icon-sm" variant="ghost" :icon="Minus" :disabled="!counts[type.id]" :aria-label="t('factory_erp.qc.remove_one', { defect: type.name })" @click="bump(type.id, -1)" />
                        <span class="tabular w-8 text-center text-[18px] font-bold" :class="counts[type.id] ? 'text-bad' : 'text-muted'">{{ formatNumber(counts[type.id] ?? 0) }}</span>
                        <AppButton size="icon-sm" :icon="Plus" :aria-label="t('factory_erp.qc.add_one', { defect: type.name })" @click="bump(type.id, 1)" />
                    </li>
                </ul>

                <div class="mt-4 flex items-center gap-3 rounded-xl border px-3 py-2 text-[14px]" :class="look[liveColour].box" role="status">
                    <span class="grid h-8 w-8 place-items-center rounded-full border font-bold" :class="look[liveColour].box">{{ look[liveColour].letter }}</span>
                    <span class="font-semibold">{{ t(`factory_erp.inline.colours.${liveColour}`) }}</span>
                    <span>{{ t('factory_erp.qc.found', { count: formatNumber(defects) }) }}</span>
                </div>
                <AppField v-slot="{ id }" class="mt-3" :label="t('factory_erp.issues.note')">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
                </AppField>
                <AppButton class="mt-4 h-12 w-full text-[15px]" variant="primary" :icon="Save" :loading="saving" :disabled="!ready" @click="save">{{ t('factory_erp.inline.save') }}</AppButton>
            </section>

            <section class="card mb-5">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.inline.board') }}</h2></header>
                <EmptyState v-if="!state.board.length" compact :icon="TrafficCone" :title="t('factory_erp.inline.empty_title')" :text="t('factory_erp.inline.empty_text')" />
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="text-start text-[12px] text-muted">
                                <th class="px-4 py-2 text-start font-medium">{{ t('factory_erp.inline.operator') }}</th>
                                <th v-for="round in rounds" :key="round" class="px-1 py-2 text-center font-medium">{{ formatNumber(round) }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="row in state.board" :key="`${row.employee_id}|${row.operation_id}`">
                                <td class="px-4 py-2">
                                    <p class="font-medium text-fg">{{ who(row) }}</p>
                                    <AppBadge v-if="row.suggest_capa" tone="bad" :icon="AlertTriangle">{{ t('factory_erp.inline.suggest_capa') }}</AppBadge>
                                </td>
                                <td v-for="round in rounds" :key="round" class="px-1 py-2 text-center">
                                    <span v-if="cell(row, round)" class="inline-grid h-9 w-11 place-items-center rounded-lg border font-bold tabular" :class="look[cell(row, round).colour].box"
                                        :title="t(`factory_erp.inline.colours.${cell(row, round).colour}`)">
                                        {{ look[cell(row, round).colour].letter }}{{ formatNumber(cell(row, round).defects) }}
                                    </span>
                                    <span v-else class="text-muted">·</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.output.today') }}</h2></header>
                <EmptyState v-if="!state.items.length" compact :icon="TrafficCone" :title="t('factory_erp.inline.empty_title')" :text="t('factory_erp.inline.empty_text')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in state.items" :key="item.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="item.voided_at ? 'opacity-70' : ''">
                        <AppBadge :tone="tone[item.colour]" dot>{{ t(`factory_erp.inline.colours.${item.colour}`) }}</AppBadge>
                        <div class="min-w-0 flex-1">
                            <p class="text-[13.5px] text-fg" :class="item.voided_at ? 'line-through' : ''">
                                {{ t('factory_erp.inline.line_text', { round: formatNumber(item.round), who: who(item), order: orderNumber(item.order_id), checked: formatNumber(item.checked), defects: formatNumber(item.defects) }) }}
                            </p>
                            <p v-if="item.by_type.length" class="text-[12px] text-muted">{{ item.by_type.map((row) => `${typeName(row.defect_type_id)} ${formatNumber(row.count)}`).join(' · ') }}</p>
                            <p v-if="item.voided_at" class="text-[12px] text-bad">{{ t('factory_erp.cutting.voided_because', { reason: item.void_reason }) }}</p>
                        </div>
                        <AppBadge v-if="item.voided_at" tone="bad">{{ t('factory_erp.cutting.void_badge') }}</AppBadge>
                        <AppButton v-else-if="canCheck" size="sm" variant="ghost" :icon="Ban" @click="voiding = item; reason = ''">{{ t('factory_erp.cutting.void') }}</AppButton>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="voiding !== null" tone="bad" confirm :icon="Ban" :title="t('factory_erp.inline.void_title')" :description="t('factory_erp.inline.void_text')" @close="voiding = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('factory_erp.qc.void_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="saving" :disabled="reason.trim().length < 3" @click="voidCheck">{{ t('factory_erp.cutting.void') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
