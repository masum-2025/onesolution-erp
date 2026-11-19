<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Calculator, Check, FilePen, Plus, Save, Send, Trash2, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, MoneyInput, PageFrame, confirmAction, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { bpToPercent, cpmToText, firstError, LINE_KINDS, milliToText, money, percentToBp, previewTotals, quantityToMilli, statusTone, textToCpm } from '../lib';

/**
 * One cost sheet revision. While a draft (for who costs): minutes, cost per
 * minute, overhead and profit, and its lines (materials: consumption,
 * wastage and price; fixed amounts; percentages of the costs above), with
 * the totals worked out as one types (the server's are the ones saved).
 * Then: send for approval, approved or given back by someone else, a new
 * revision once approved. Printed or exported as the sheet.
 */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const record = useResource(() => dev.costSheet(route.params.id));
const sheet = computed(() => record.data.value?.data ?? null);
const lookups = useResource(() => dev.lookups());
const components = computed(() => lookups.data.value?.data?.cost_components ?? []);
const editing = computed(() => !!sheet.value?.can?.edit);
const busy = ref(null);
const errors = ref({});

// The draft being edited: header numbers as typed text, lines with numbers (text kept for the inputs).
const head = reactive({ currency_code: '', smv: '', cpm: '', overhead: '', profit: '', note: '' });
const lines = ref([]);
watch(sheet, (value) => {
    if (!value) return;
    Object.assign(head, {
        currency_code: value.currency_code, smv: milliToText(value.smv_milli), cpm: cpmToText(value.cost_per_minute_milli, value.currency_code),
        overhead: bpToPercent(value.overhead_bp), profit: bpToPercent(value.profit_bp), note: value.note ?? '',
    });
    lines.value = (value.lines ?? []).map((line) => ({
        ...line, consumption: milliToText(line.consumption_milli), wastage: bpToPercent(line.wastage_bp), rate: bpToPercent(line.rate_bp),
    }));
    errors.value = {};
}, { immediate: true });

const smvMilli = computed(() => (head.smv.trim() === '' ? 0 : quantityToMilli(head.smv)));
const cpmMilli = computed(() => textToCpm(head.cpm, head.currency_code));
const overheadBp = computed(() => percentToBp(head.overhead, { empty: 0 }));
const profitBp = computed(() => percentToBp(head.profit, { empty: 0 }));
const parsed = computed(() => lines.value.map((line) => ({
    kind: line.kind, component_id: line.component_id || null, item_id: line.item_id || null, description: (line.description ?? '').trim() || null,
    ...(line.kind === 'material' ? { consumption_milli: quantityToMilli(line.consumption) ?? null, wastage_bp: percentToBp(line.wastage, { empty: 0 }), unit_price_minor: line.unit_price_minor ?? null } : {}),
    ...(line.kind === 'fixed' ? { amount_minor: line.amount_minor ?? null } : {}),
    ...(line.kind === 'percent' ? { rate_bp: percentToBp(line.rate, { empty: null }) } : {}),
})));
const invalid = computed(() => [smvMilli.value, cpmMilli.value, overheadBp.value, profitBp.value].includes(null)
    || parsed.value.some((line) => Object.entries(line).some(([key, value]) => value === null && !['component_id', 'item_id', 'description'].includes(key))));
const totals = computed(() => (editing.value
    ? previewTotals({ per_pieces: sheet.value.per_pieces, smv_milli: smvMilli.value ?? 0, cost_per_minute_milli: cpmMilli.value ?? 0, overhead_bp: overheadBp.value ?? 0, profit_bp: profitBp.value ?? 0 }, parsed.value)
    : { ...sheet.value, amounts: (sheet.value?.lines ?? []).map((line) => line.amount_minor) }));

const componentsOf = (kind) => components.value.filter((component) => component.kind === kind);
function addLine(kind) {
    lines.value.push({ kind, component_id: componentsOf(kind)[0]?.id ?? '', item_id: null, item_sku: null, item_name: null, description: '', consumption: '', wastage: '', unit_price_minor: null, amount_minor: null, rate: '' });
}
const removeLine = (index) => lines.value.splice(index, 1);
function changeKind(line, kind) {
    line.kind = kind;
    line.component_id = componentsOf(kind)[0]?.id ?? '';
}

async function save() {
    busy.value = 'save';
    errors.value = {};
    try {
        await dev.updateCostSheet(sheet.value.id, {
            base_version: sheet.value.version, currency_code: head.currency_code.trim().toUpperCase(), smv_milli: smvMilli.value, cost_per_minute_milli: cpmMilli.value,
            overhead_bp: overheadBp.value, profit_bp: profitBp.value, note: head.note.trim() || null, lines: parsed.value,
        });
        toast.success(t('product_dev.common.saved'));
        record.reload();
        return true;
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
        if (error.code === 'version_conflict') record.reload();
        return false;
    } finally {
        busy.value = null;
    }
}

async function step(name) {
    const reason = name === 'return';
    const confirmed = await confirmAction({
        title: t(`product_dev.sheet.confirm.${name}_title`), message: t(`product_dev.sheet.confirm.${name}_text`),
        confirmLabel: t(`product_dev.steps.${name}`), reason: reason ? 'required' : 'none', danger: reason,
    });
    if (!confirmed) return;
    if (name === 'submit' && !(await save())) return;
    busy.value = name;
    try {
        const fresh = name === 'submit' ? (await dev.costSheet(sheet.value.id)).data : sheet.value;
        await dev.costSheetStep(sheet.value.id, name, { base_version: fresh.version, ...(reason ? { reason: confirmed.reason } : {}) });
        toast.success(t(`product_dev.sheet.done.${name}`));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

async function revise() {
    busy.value = 'revise';
    try {
        const { data } = await dev.createCostSheet(sheet.value.style_id, { from: 'last', op_id: newOpId() });
        toast.success(t('product_dev.sheet.done.new'));
        router.push({ name: 'product-dev-cost-sheet', params: { id: data.id } });
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const lineLabel = (line) => line.component ?? components.value.find((component) => component.id === line.component_id)?.name ?? t(`product_dev.line_kinds.${line.kind}`);
const exported = computed(() => (sheet.value ? {
    module: 'product_dev',
    page: 'product_dev.cost_sheet',
    subtitle: [`${sheet.value.number} / ${sheet.value.revision}`, `${sheet.value.style_code} · ${sheet.value.style_name}`, t('product_dev.sheet.per', { count: sheet.value.per_pieces })].join(' · '),
    columns: [
        { key: 'component', label: t('product_dev.sheet.line'), value: (row) => [lineLabel(row), row.item_name ?? row.description].filter(Boolean).join(' · ') },
        { key: 'consumption_milli', label: t('product_dev.sheet.consumption'), value: (row) => (row.kind === 'material' ? milliToText(row.consumption_milli) : '') },
        { key: 'wastage_bp', label: t('product_dev.sheet.wastage'), value: (row) => (row.kind === 'material' ? `${bpToPercent(row.wastage_bp)}%` : '') },
        { key: 'unit_price_minor', label: t('product_dev.sheet.price'), value: (row) => (row.kind === 'material' ? money(row.unit_price_minor, sheet.value.currency_code) : (row.kind === 'percent' ? `${bpToPercent(row.rate_bp)}%` : '')) },
        { key: 'amount_minor', label: t('product_dev.sheet.amount'), value: (row) => money(row.amount_minor, sheet.value.currency_code) },
    ],
    rows: [
        ...sheet.value.lines,
        { kind: 'total', component: t('product_dev.sheet.labour'), amount_minor: sheet.value.labour_minor },
        { kind: 'total', component: t('product_dev.sheet.overhead'), amount_minor: sheet.value.overhead_minor },
        { kind: 'total', component: t('product_dev.sheet.total_cost'), amount_minor: sheet.value.total_cost_minor },
        { kind: 'total', component: t('product_dev.sheet.profit'), amount_minor: sheet.value.profit_minor },
        { kind: 'total', component: t('product_dev.sheet.price_total'), amount_minor: sheet.value.price_minor },
        { kind: 'total', component: t('product_dev.sheet.piece'), amount_minor: sheet.value.piece_price_minor },
    ],
} : null));
</script>

<template>
    <PageFrame guide="product_dev.guide.cost_sheet" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }"
               :title="sheet ? `${sheet.style_code ?? ''} · ${sheet.style_name ?? ''}` : ''" :description="sheet ? `${sheet.number} · ${t('product_dev.sheet.revision', { n: sheet.revision })}` : ''"
               :resource="record" width="xl" :export="exported" :not-found="{ icon: Calculator, title: t('product_dev.sheet.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="sheet ? { name: 'product-dev-style', params: { id: sheet.style_id }, query: { tab: 'costs' } } : { name: 'product-dev-cost-sheets' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('product_dev.sheets.title') }}</AppButton>
        </template>
        <template v-if="sheet" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(sheet.status)" dot>{{ t(`product_dev.status.${sheet.status}`) }}</AppBadge></span>
        </template>
        <template v-if="sheet" #actions>
            <div class="flex flex-wrap gap-2 print:hidden">
                <AppButton v-if="sheet.can.edit" variant="secondary" :icon="Save" :loading="busy === 'save'" :disabled="invalid" @click="save">{{ t('product_dev.common.save') }}</AppButton>
                <AppButton v-if="sheet.can.submit" variant="primary" :icon="Send" :loading="busy === 'submit'" :disabled="invalid" @click="step('submit')">{{ t('product_dev.steps.submit') }}</AppButton>
                <AppButton v-if="sheet.can.approve" variant="primary" :icon="Check" :loading="busy === 'approve'" @click="step('approve')">{{ t('product_dev.steps.approve') }}</AppButton>
                <AppButton v-if="sheet.can.return" variant="ghost" :icon="Undo2" @click="step('return')">{{ t('product_dev.steps.return') }}</AppButton>
                <AppButton v-if="sheet.can.revise" variant="secondary" :icon="FilePen" :loading="busy === 'revise'" @click="revise">{{ t('product_dev.sheet.new_revision') }}</AppButton>
            </div>
        </template>

        <template v-if="sheet">
            <p v-if="sheet.status === 'draft' && sheet.return_reason" class="mb-4 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn" role="status">{{ t('product_dev.sheet.given_back', { reason: sheet.return_reason }) }}</p>
            <p v-if="sheet.status === 'submitted'" class="mb-4 rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted" role="status">{{ t('product_dev.sheet.waiting') }}</p>
            <p v-if="sheet.status === 'approved'" class="mb-4 rounded-xl bg-ok-soft px-4 py-3 text-[13px] text-ok" role="status">{{ t('product_dev.sheet.approved_by', { name: sheet.approved_by ?? '—' }) }}</p>

            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-5">
                <div>
                    <label class="mb-1 block text-[12.5px] text-muted" for="sheet-currency">{{ t('product_dev.fields.currency') }}</label>
                    <input v-if="editing" id="sheet-currency" v-model="head.currency_code" class="field-input font-mono uppercase" maxlength="3" dir="ltr" />
                    <p v-else class="font-mono text-[14px]" dir="ltr">{{ sheet.currency_code }}</p>
                    <p v-if="firstError(errors, 'currency_code')" class="mt-1 text-[12px] text-bad">{{ firstError(errors, 'currency_code') }}</p>
                </div>
                <div>
                    <label class="mb-1 block text-[12.5px] text-muted" for="sheet-smv">{{ t('product_dev.sheet.smv') }}</label>
                    <input v-if="editing" id="sheet-smv" v-model="head.smv" class="field-input tabular" inputmode="decimal" :aria-invalid="smvMilli === null" />
                    <p v-else class="tabular text-[14px]">{{ milliToText(sheet.smv_milli) || '0' }}</p>
                </div>
                <div>
                    <label class="mb-1 block text-[12.5px] text-muted" for="sheet-cpm">{{ t('product_dev.sheet.cpm') }}</label>
                    <input v-if="editing" id="sheet-cpm" v-model="head.cpm" class="field-input tabular" inputmode="decimal" :aria-invalid="cpmMilli === null" />
                    <p v-else class="tabular text-[14px]">{{ cpmToText(sheet.cost_per_minute_milli, sheet.currency_code) || '0' }}</p>
                </div>
                <div>
                    <label class="mb-1 block text-[12.5px] text-muted" for="sheet-overhead">{{ t('product_dev.sheet.overhead_percent') }}</label>
                    <input v-if="editing" id="sheet-overhead" v-model="head.overhead" class="field-input tabular" inputmode="decimal" :aria-invalid="overheadBp === null" />
                    <p v-else class="tabular text-[14px]">{{ bpToPercent(sheet.overhead_bp) }}%</p>
                </div>
                <div>
                    <label class="mb-1 block text-[12.5px] text-muted" for="sheet-profit">{{ t('product_dev.sheet.profit_percent') }}</label>
                    <input v-if="editing" id="sheet-profit" v-model="head.profit" class="field-input tabular" inputmode="decimal" :aria-invalid="profitBp === null" />
                    <p v-else class="tabular text-[14px]">{{ bpToPercent(sheet.profit_bp) }}%</p>
                </div>
                <p class="col-span-2 text-[12.5px] text-muted sm:col-span-5">{{ t('product_dev.sheet.per_hint', { count: sheet.per_pieces }) }}</p>
            </section>

            <section class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('product_dev.sheet.lines') }}</h2>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[760px] text-[13px]">
                        <thead>
                            <tr class="text-[12px] text-muted">
                                <th class="px-5 py-2 text-start font-medium">{{ t('product_dev.sheet.line') }}</th>
                                <th class="w-28 py-2 text-end font-medium">{{ t('product_dev.sheet.consumption') }}</th>
                                <th class="w-20 py-2 text-end font-medium">{{ t('product_dev.sheet.wastage') }}</th>
                                <th class="w-36 py-2 text-end font-medium">{{ t('product_dev.sheet.price_or_rate') }}</th>
                                <th class="w-32 px-5 py-2 text-end font-medium">{{ t('product_dev.sheet.amount') }}</th>
                                <th v-if="editing" class="w-10"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="(line, index) in (editing ? lines : sheet.lines)" :key="index" class="align-top">
                                <td class="px-5 py-2">
                                    <template v-if="editing">
                                        <div class="flex flex-wrap gap-2">
                                            <select class="field-input w-auto" :value="line.kind" :aria-label="t('product_dev.sheet.kind')" @change="changeKind(line, $event.target.value)">
                                                <option v-for="kind in LINE_KINDS" :key="kind" :value="kind">{{ t(`product_dev.line_kinds.${kind}`) }}</option>
                                            </select>
                                            <select v-model="line.component_id" class="field-input w-auto" :aria-label="t('product_dev.sheet.component')">
                                                <option value="">—</option>
                                                <option v-for="component in componentsOf(line.kind)" :key="component.id" :value="component.id">{{ component.name }}</option>
                                            </select>
                                        </div>
                                        <p v-if="line.item_sku" class="mt-1 text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ line.item_sku }}</span> · {{ line.item_name }}</p>
                                        <input v-else v-model="line.description" class="field-input mt-1" maxlength="150" :placeholder="t('product_dev.sheet.description')" :aria-label="t('product_dev.sheet.description')" />
                                        <p v-if="firstError(errors, `lines.${index}.component_id`)" class="mt-1 text-[12px] text-bad">{{ firstError(errors, `lines.${index}.component_id`) }}</p>
                                    </template>
                                    <template v-else>
                                        <span class="block font-medium">{{ lineLabel(line) }}</span>
                                        <span v-if="line.item_name || line.description" class="block text-[12.5px] text-muted">{{ line.item_sku ? `${line.item_sku} · ${line.item_name}` : line.description }}</span>
                                    </template>
                                </td>
                                <td class="py-2 ps-2 text-end">
                                    <template v-if="line.kind === 'material'">
                                        <input v-if="editing" v-model="line.consumption" class="field-input tabular text-end" inputmode="decimal" :aria-label="t('product_dev.sheet.consumption')" :aria-invalid="quantityToMilli(line.consumption) === null" />
                                        <span v-else class="tabular">{{ milliToText(line.consumption_milli) }}</span>
                                    </template>
                                </td>
                                <td class="py-2 ps-2 text-end">
                                    <template v-if="line.kind === 'material'">
                                        <input v-if="editing" v-model="line.wastage" class="field-input tabular text-end" inputmode="decimal" :aria-label="t('product_dev.sheet.wastage')" />
                                        <span v-else class="tabular">{{ bpToPercent(line.wastage_bp) }}%</span>
                                    </template>
                                </td>
                                <td class="py-2 ps-2 text-end">
                                    <template v-if="line.kind === 'material'">
                                        <MoneyInput v-if="editing" v-model="line.unit_price_minor" :currency="head.currency_code || null" :aria-label="t('product_dev.sheet.price')" />
                                        <span v-else class="tabular">{{ money(line.unit_price_minor, sheet.currency_code) }}</span>
                                    </template>
                                    <template v-else-if="line.kind === 'fixed'">
                                        <MoneyInput v-if="editing" v-model="line.amount_minor" :currency="head.currency_code || null" :aria-label="t('product_dev.sheet.amount')" />
                                    </template>
                                    <template v-else>
                                        <input v-if="editing" v-model="line.rate" class="field-input tabular text-end" inputmode="decimal" :aria-label="t('product_dev.sheet.rate')" :placeholder="'%'" />
                                        <span v-else class="tabular">{{ bpToPercent(line.rate_bp) }}%</span>
                                    </template>
                                </td>
                                <td class="tabular px-5 py-2 text-end font-medium">{{ money(totals.amounts[index] ?? 0, head.currency_code || sheet.currency_code) }}</td>
                                <td v-if="editing" class="py-2 pe-3 text-end">
                                    <AppButton size="sm" variant="ghost" :icon="Trash2" :aria-label="t('product_dev.common.remove')" @click="removeLine(index)" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="!(editing ? lines : sheet.lines).length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.sheet.no_lines') }}</p>
                <div v-if="editing" class="flex flex-wrap gap-2 border-t border-line px-5 py-3 print:hidden">
                    <AppButton v-for="kind in LINE_KINDS" :key="kind" size="sm" variant="secondary" :icon="Plus" @click="addLine(kind)">{{ t(`product_dev.sheet.add_${kind}`) }}</AppButton>
                </div>
            </section>

            <section class="card grid grid-cols-2 gap-x-6 gap-y-2 p-5 text-[13.5px] sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.materials') }}</p><p class="tabular font-medium">{{ money(totals.material_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.labour') }}</p><p class="tabular font-medium">{{ money(totals.labour_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.other') }}</p><p class="tabular font-medium">{{ money(totals.other_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.overhead') }}</p><p class="tabular font-medium">{{ money(totals.overhead_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.total_cost') }}</p><p class="tabular font-semibold">{{ money(totals.total_cost_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.profit') }}</p><p class="tabular font-medium">{{ money(totals.profit_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.per', { count: sheet.per_pieces }) }}</p><p class="tabular font-semibold">{{ money(totals.price_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.sheet.piece') }}</p><p class="tabular text-[18px] font-semibold text-brand-text">{{ money(totals.piece_price_minor, head.currency_code || sheet.currency_code) }}</p></div>
                <p v-if="editing" class="col-span-2 text-[12px] text-muted sm:col-span-4">{{ t('product_dev.sheet.preview_hint') }}</p>
            </section>

            <section v-if="editing" class="card mt-5 p-5 print:hidden">
                <label class="mb-1 block text-[12.5px] text-muted" for="sheet-note">{{ t('product_dev.fields.note') }}</label>
                <textarea id="sheet-note" v-model="head.note" class="field-input" rows="2" maxlength="2000" />
            </section>
            <p v-else-if="sheet.note" class="card mt-5 whitespace-pre-line p-5 text-[13.5px]">{{ sheet.note }}</p>
        </template>
    </PageFrame>
</template>
