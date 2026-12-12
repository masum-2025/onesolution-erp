<script setup>
import { computed, ref, watch } from 'vue';
import { AlertTriangle, CheckCircle2, PenLine, Plus, Trash2, XCircle } from 'lucide-vue-next';
import { MoneyInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { hoursText } from '../lib';

/**
 * A project's budget against its actual cost (PJ-7). Lines by category; spent
 * is approved time at each person's cost rate plus what Expenses and
 * Procurement spent for the project. Yellow from the company's warning
 * share (a rule), red over the budget; each state also says it in words.
 * Only shown to who bills projects or sees payroll (the server refuses
 * others); only who bills changes it.
 */
const props = defineProps({
    project: { type: Object, required: true }, // { id }
    calls: { type: Object, required: true },
});

const KNOWN = ['labour', 'materials', 'expenses', 'other'];
const lines = ref([]);
const meta = ref(null);
const state = ref('loading'); // loading | ready | error
const busy = ref(false);
const editing = ref(null); // null, or { line?, kind, own, amount, note }
const errors = ref({});
const allCosts = ref(false);

const summary = computed(() => meta.value?.summary ?? null);
const currency = computed(() => summary.value?.currency_code);
const money = (amount) => formatMoney({ amount, currency: currency.value });
const costs = computed(() => (allCosts.value ? summary.value?.costs ?? [] : (summary.value?.costs ?? []).slice(0, 8)));
const categoryName = (key) => (KNOWN.includes(key) ? t(`projects.budget.categories.${key}`) : key);
const tones = { ok: 'ok', warn: 'warn', over: 'bad' };
const icons = { ok: CheckCircle2, warn: AlertTriangle, over: XCircle };
const bar = { ok: 'bg-ok', warn: 'bg-warn', over: 'bg-bad' };
const ink = { ok: 'text-ok', warn: 'text-warn', over: 'text-bad' };
const width = (figures) => `${Math.min(100, figures.percent ?? (figures.spent_minor > 0 ? 100 : 0))}%`;

async function load() {
    try {
        const result = await props.calls.budget(props.project.id);
        lines.value = result.data;
        meta.value = result.meta;
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
watch(() => props.project.id, load, { immediate: true });

async function run(call) {
    if (busy.value) return null;
    busy.value = true;
    try {
        return await call();
    } catch (failure) {
        if (['version_conflict', 'budget_line_not_found'].includes(failure.code)) await load();
        return failure;
    } finally {
        busy.value = false;
    }
}

function open(line = null) {
    errors.value = {};
    const known = !line || KNOWN.includes(line.category);
    editing.value = {
        line, opId: newOpId(),
        kind: line ? (known ? line.category : '_own') : 'labour',
        own: line && !known ? line.category : '',
        amount: line?.amount_minor ?? null,
        note: line?.note ?? '',
    };
}

async function save() {
    const edit = editing.value;
    const body = { category: edit.kind === '_own' ? edit.own.trim() : edit.kind, amount_minor: edit.amount ?? 0, note: edit.note.trim() || null };
    const result = await run(() => (edit.line
        ? props.calls.changeBudgetLine(props.project.id, edit.line.id, { ...body, base_version: edit.line.version })
        : props.calls.addBudgetLine(props.project.id, { ...body, op_id: edit.opId })));
    if (result instanceof Error) {
        errors.value = result.errors ?? {};
        if (!result.errors) toast.error(result.message);
        return;
    }
    editing.value = null;
    toast.success(t('projects.budget.saved'));
    await load();
}

async function remove(line) {
    const answer = await confirmAction({
        title: t('projects.budget.remove_title'),
        message: t('projects.budget.remove_text', { name: categoryName(line.category), amount: money(line.amount_minor) }),
        confirmLabel: t('projects.budget.remove'),
        danger: true,
    });
    if (!answer) return;
    const result = await run(() => props.calls.removeBudgetLine(props.project.id, line.id, line.version));
    if (result instanceof Error) return toast.error(result.message);
    await load();
    // Undo: the same line added again.
    toast.success(t('projects.budget.removed'), { action: { label: t('projects.team.undo'), run: () => restore(line) } });
}
async function restore(line) {
    const result = await run(() => props.calls.addBudgetLine(props.project.id, { category: line.category, amount_minor: line.amount_minor, note: line.note, op_id: newOpId() }));
    if (result instanceof Error) toast.error(result.message);
    await load();
}
</script>

<template>
    <section class="card mb-5 px-5 py-4" :aria-label="t('projects.budget.title')">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-[14.5px] font-semibold">{{ t('projects.budget.title') }}</h2>
            <span class="flex flex-wrap gap-1.5">
                <AppButton v-if="state === 'ready' && meta.can.edit" size="sm" variant="secondary" :icon="Plus" @click="open()">{{ t('projects.budget.add') }}</AppButton>
            </span>
        </div>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.budget.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.budget.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <p v-if="!lines.length && !summary.total.spent_minor" class="text-[13px] text-muted">
                {{ t(meta.can.edit ? 'projects.budget.empty' : 'projects.budget.empty_read') }}
            </p>
            <template v-else>
                <!-- In all: budget, spent, left, % used, and the state in words. -->
                <div class="mb-4 rounded-xl border border-line p-3">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <p class="flex items-center gap-1.5 text-[13.5px] font-medium">
                            <component :is="icons[summary.total.state]" class="size-4" :class="ink[summary.total.state]" aria-hidden="true" />
                            {{ t(`projects.budget.states.${summary.total.state}`, { percent: summary.warn_percent }) }}
                        </p>
                        <span v-if="summary.total.percent !== null" class="tabular text-[13px] text-muted">{{ t('projects.budget.used', { percent: formatNumber(summary.total.percent) }) }}</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="summary.total.percent ?? 0" aria-valuemin="0" aria-valuemax="100" :aria-label="t('projects.budget.title')">
                        <div class="h-full rounded-full" :class="bar[summary.total.state]" :style="{ inlineSize: width(summary.total) }" />
                    </div>
                    <dl class="mt-3 grid grid-cols-3 gap-2 text-[12.5px]">
                        <div><dt class="text-muted">{{ t('projects.budget.budget') }}</dt><dd class="tabular text-[14px] font-semibold">{{ money(summary.total.budget_minor) }}</dd></div>
                        <div><dt class="text-muted">{{ t('projects.budget.spent') }}</dt><dd class="tabular text-[14px] font-semibold">{{ money(summary.total.spent_minor) }}</dd></div>
                        <div>
                            <dt class="text-muted">{{ t('projects.budget.left') }}</dt>
                            <dd class="tabular text-[14px] font-semibold" :class="summary.total.left_minor < 0 ? 'text-bad' : ''">{{ money(summary.total.left_minor) }}</dd>
                        </div>
                    </dl>
                </div>

                <!-- Per category. -->
                <div class="mb-3 overflow-x-auto">
                    <table class="w-full text-[12.5px]">
                        <thead class="text-muted">
                            <tr>
                                <th class="py-1 text-start font-medium">{{ t('projects.budget.category') }}</th>
                                <th class="py-1 text-end font-medium">{{ t('projects.budget.budget') }}</th>
                                <th class="py-1 text-end font-medium">{{ t('projects.budget.spent') }}</th>
                                <th class="py-1 text-end font-medium">{{ t('projects.budget.left') }}</th>
                                <th class="py-1 text-end font-medium">%</th>
                            </tr>
                        </thead>
                        <tbody class="tabular">
                            <tr v-for="row in summary.categories" :key="row.category" class="border-t border-line">
                                <td class="py-1.5" dir="auto">{{ categoryName(row.category) }}</td>
                                <td class="py-1.5 text-end">{{ money(row.budget_minor) }}</td>
                                <td class="py-1.5 text-end">{{ money(row.spent_minor) }}</td>
                                <td class="py-1.5 text-end" :class="row.left_minor < 0 ? 'text-bad' : ''">{{ money(row.left_minor) }}</td>
                                <td class="py-1.5 text-end"><AppBadge :tone="tones[row.state]">{{ row.percent === null ? t('projects.budget.no_budget') : `${formatNumber(row.percent)}%` }}</AppBadge></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Where labour cost comes from, and what is not counted. -->
                <p v-if="summary.labour.approved_minutes" class="mb-1 text-[12.5px] text-muted">
                    {{ t('projects.budget.labour_note', { time: hoursText(summary.labour.approved_minutes), amount: money(summary.labour.cost_minor) }) }}
                </p>
                <p v-if="summary.labour.unpriced_minutes" class="mb-1 text-[12.5px] text-warn">
                    {{ t('projects.budget.unpriced', { time: hoursText(summary.labour.unpriced_minutes) }) }}
                    <RouterLink :to="{ name: 'projects-cost-rates' }" class="ms-1 underline">{{ t('projects.budget.set_rates') }}</RouterLink>
                </p>
                <p v-for="other in summary.other_currencies" :key="other.currency" class="mb-1 text-[12.5px] text-muted">
                    {{ t('projects.budget.other_currency', { amount: formatMoney({ amount: other.amount_minor, currency: other.currency }), count: formatNumber(other.count) }) }}
                </p>

                <!-- The lines. -->
                <h3 v-if="lines.length" class="mb-1.5 mt-3 text-[13px] font-semibold text-fg-2">{{ t('projects.budget.lines') }}</h3>
                <ul v-if="lines.length" class="space-y-1.5">
                    <li v-for="line in lines" :key="line.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border border-line px-3 py-2">
                        <span class="min-w-0 flex-1 text-[13px]" dir="auto">
                            <span class="font-medium">{{ categoryName(line.category) }}</span>
                            <span v-if="line.note" class="text-muted"> · {{ line.note }}</span>
                        </span>
                        <span class="tabular text-[13.5px] font-semibold">{{ money(line.amount_minor) }}</span>
                        <span v-if="meta.can.edit" class="flex gap-1">
                            <AppButton size="icon" variant="ghost" :icon="PenLine" :disabled="busy" :aria-label="t('projects.budget.edit')" @click="open(line)" />
                            <AppButton size="icon" variant="ghost" :icon="Trash2" :disabled="busy" :aria-label="t('projects.budget.remove')" @click="remove(line)" />
                        </span>
                    </li>
                </ul>

                <!-- Cost from Expenses and Procurement. -->
                <template v-if="summary.costs.length">
                    <h3 class="mb-1.5 mt-3 text-[13px] font-semibold text-fg-2">{{ t('projects.budget.costs') }}</h3>
                    <ul class="divide-y divide-line rounded-xl border border-line">
                        <li v-for="(cost, index) in costs" :key="index" class="flex flex-wrap items-center gap-x-3 gap-y-0.5 px-3 py-2 text-[13px]">
                            <span class="text-[12.5px] text-muted">{{ formatDate(cost.on) }}</span>
                            <span class="min-w-0 flex-1 truncate" dir="auto">{{ cost.label }}<span v-if="cost.reference" class="text-muted"> · {{ cost.reference }}</span></span>
                            <AppBadge tone="outline">{{ categoryName(cost.category) }}</AppBadge>
                            <span class="tabular font-medium">{{ money(cost.amount_minor) }}</span>
                        </li>
                    </ul>
                    <button v-if="summary.costs.length > costs.length" type="button" class="mt-2 text-[12.5px] text-brand-text underline" @click="allCosts = true">
                        {{ t('projects.budget.show_all', { count: formatNumber(summary.costs.length) }) }}
                    </button>
                </template>
            </template>
        </template>

        <AppDialog :open="!!editing" :title="editing?.line ? t('projects.budget.edit_title') : t('projects.budget.add_title')" @close="editing = null">
            <form v-if="editing" id="budget-line" class="grid gap-3" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('projects.budget.category')" :hint="t('projects.budget.category_hint')" :error="editing.kind !== '_own' ? errors.category?.[0] : null">
                    <select :id="id" v-model="editing.kind" class="field-input">
                        <option v-for="key in KNOWN" :key="key" :value="key">{{ t(`projects.budget.categories.${key}`) }}</option>
                        <option value="_own">{{ t('projects.budget.own_category') }}</option>
                    </select>
                </AppField>
                <AppField v-if="editing.kind === '_own'" v-slot="{ id }" :label="t('projects.budget.own_name')" :error="errors.category?.[0]">
                    <input :id="id" v-model="editing.own" class="field-input" maxlength="40" :placeholder="t('projects.budget.own_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('projects.budget.amount', { currency })" :error="errors.amount_minor?.[0]">
                    <MoneyInput :id="id" v-model="editing.amount" :currency="currency" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('projects.budget.note')" :error="errors.note?.[0]" optional>
                    <input :id="id" v-model="editing.note" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="budget-line" :loading="busy"
                    :disabled="!editing || editing.amount === null || (editing.kind === '_own' && editing.own.trim().length < 2)">
                    {{ t('projects.common.save') }}
                </AppButton>
            </template>
        </AppDialog>
    </section>
</template>
