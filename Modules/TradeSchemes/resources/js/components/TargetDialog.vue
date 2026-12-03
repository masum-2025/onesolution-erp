<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Search, Target, Trash2, Users } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, MoneyInput, TranslatedFields, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, milliToText, toMilli } from '../lib';

/**
 * A dealer target made or changed (draft or sent back only): its name,
 * whether it counts value or quantity, monthly or quarterly (the month or
 * quarter of its start day), and a line per dealer for all items, one item
 * or one category with the amount to reach. "Add every dealer" fills a line
 * for each dealer the person looks after. A new target carries an op_id, so
 * sending twice makes it once; sending lines replaces all of them.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    target: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const look = ref(null);
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

const blank = () => ({ name: {}, basis: 'value', period: 'monthly', starts_on: localToday().slice(0, 8) + '01', note: '', lines: [] });
const form = reactive(blank());
const lineOf = (row, basis) => ({
    dealer_id: row.dealer_id, what: row.item_id ? 'item' : row.category_id ? 'category' : 'all',
    item_id: row.item_id ?? null, item_name: row.item_name ?? '', sku: row.sku ?? '', category_id: row.category_id ?? '',
    amount_minor: basis === 'value' ? row.amount : null, amount_text: basis === 'quantity' ? milliToText(row.amount) : '',
});

watch(() => props.open, async (open) => {
    if (!open) return;
    const row = props.target;
    Object.assign(form, row ? {
        name: { ...(row.names ?? {}) }, basis: row.basis, period: row.period, starts_on: row.starts_on, note: row.note ?? '',
        lines: (row.lines ?? []).map((line) => lineOf(line, row.basis)),
    } : blank());
    errors.value = {};
    opId = newOpId();
    picking.value = null;
    if (!look.value) {
        try {
            look.value = (await props.api.lookups()).data;
        } catch (error) {
            toast.error(error.message);
        }
    }
});
const currency = computed(() => props.target?.currency ?? look.value?.currency ?? null);

function addLine(dealerId = '') {
    form.lines.push({ dealer_id: dealerId, what: 'all', item_id: null, item_name: '', sku: '', category_id: '', amount_minor: null, amount_text: '' });
}
function addEveryDealer() {
    const taken = new Set(form.lines.filter((line) => line.what === 'all').map((line) => line.dealer_id));
    for (const dealer of look.value?.dealers ?? []) {
        if (!taken.has(dealer.id)) addLine(dealer.id);
    }
}
const removeLine = (index) => form.lines.splice(index, 1);

// An item found by SKU or name for the line being picked.
const picking = ref(null);
const itemSearch = ref('');
const found = ref([]);
let typing;
watch(itemSearch, (text) => {
    clearTimeout(typing);
    if (!text.trim()) {
        found.value = [];
        return;
    }
    typing = setTimeout(async () => {
        try {
            found.value = (await props.api.items(text.trim())).data;
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function pickFor(index) {
    picking.value = index;
    itemSearch.value = '';
    found.value = [];
}
function choose(row) {
    Object.assign(form.lines[picking.value], { item_id: row.id, item_name: row.name, sku: row.sku });
    picking.value = null;
    itemSearch.value = '';
    found.value = [];
}

const amountOf = (line) => (form.basis === 'value' ? line.amount_minor : toMilli(line.amount_text));
function lineProblem(line) {
    if (!line.dealer_id) return t('trade_schemes.target_form.need_dealer');
    if (line.what === 'item' && !line.item_id) return t('trade_schemes.target_form.need_item');
    if (line.what === 'category' && !line.category_id) return t('trade_schemes.target_form.need_category');
    if (!(amountOf(line) > 0)) return t('trade_schemes.target_form.need_amount');
    return '';
}
const keyOf = (line) => [line.dealer_id, line.what === 'item' ? line.item_id : '', line.what === 'category' ? line.category_id : ''].join('|');
const twice = computed(() => {
    const keys = form.lines.filter((line) => line.dealer_id).map(keyOf);
    return new Set(keys).size !== keys.length;
});
const ready = computed(() => form.name.en?.trim() && form.starts_on && form.lines.length && form.lines.every((line) => !lineProblem(line)) && !twice.value);

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name, basis: form.basis, period: form.period, starts_on: form.starts_on, note: form.note.trim() || null,
        lines: form.lines.map((line) => ({
            dealer_id: line.dealer_id, item_id: line.what === 'item' ? line.item_id : null,
            category_id: line.what === 'category' ? line.category_id : null, amount: amountOf(line),
        })),
    };
    try {
        const { data } = props.target
            ? await props.api.updateTarget(props.target.id, { ...body, base_version: props.target.version })
            : await props.api.createTarget({ ...body, op_id: opId });
        toast.success(t('trade_schemes.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const basisOptions = computed(() => ['value', 'quantity'].map((value) => ({ value, label: t(`trade_schemes.target_bases.${value}`) })));
const periodOptions = computed(() => ['monthly', 'quarterly'].map((value) => ({ value, label: t(`trade_schemes.periods.${value}`) })));
const whatOptions = ['all', 'item', 'category'];
const serverErrors = computed(() => Object.entries(errors.value).filter(([key]) => key.startsWith('lines')).map(([, list]) => list[0]));
</script>

<template>
    <AppDialog :open="open" :title="t(target ? 'trade_schemes.target_form.edit_title' : 'trade_schemes.target_form.new_title')" :description="t('trade_schemes.target_form.text')" :icon="Target" size="lg" @close="emit('close')">
        <form id="trade-schemes-target" class="space-y-5" novalidate @submit.prevent="save">
            <TranslatedFields v-model="form.name" :label="t('trade_schemes.fields.name')" required :maxlength="120" :errors="errors" />
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppField :label="t('trade_schemes.fields.target_basis')" :error="firstError(errors, 'basis')">
                    <AppSegmented v-model="form.basis" :options="basisOptions" :label="t('trade_schemes.fields.target_basis')" />
                </AppField>
                <AppField :label="t('trade_schemes.fields.period')" :error="firstError(errors, 'period')">
                    <AppSegmented v-model="form.period" :options="periodOptions" :label="t('trade_schemes.fields.period')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.starts_on')" :error="firstError(errors, 'starts_on')" :hint="t(`trade_schemes.target_form.period_hint_${form.period}`)">
                    <DateInput :id="id" v-model="form.starts_on" />
                </AppField>
            </div>

            <fieldset>
                <legend class="mb-1 text-[13px] font-medium">{{ t('trade_schemes.target.lines') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('trade_schemes.target_form.lines_hint') }}</p>
                <ul v-if="form.lines.length" class="mb-2 space-y-2">
                    <li v-for="(line, index) in form.lines" :key="index" class="rounded-md border border-line p-2">
                        <div class="flex flex-wrap items-end gap-2">
                            <select v-model="line.dealer_id" class="field-input min-w-[10rem] flex-1" :aria-label="t('trade_schemes.fields.dealer')">
                                <option value="" disabled>{{ t('trade_schemes.scheme_form.choose_dealer') }}</option>
                                <option v-for="row in look?.dealers ?? []" :key="row.id" :value="row.id">{{ row.name }} ({{ row.number }})</option>
                            </select>
                            <select v-model="line.what" class="field-input w-auto" :aria-label="t('trade_schemes.target_form.counts')">
                                <option v-for="value in whatOptions" :key="value" :value="value">{{ t(`trade_schemes.target_form.what_${value}`) }}</option>
                            </select>
                            <button v-if="line.what === 'item'" type="button" class="field-input min-w-[9rem] flex-1 text-start" @click="pickFor(index)">{{ line.item_name || t('trade_schemes.target_form.choose_item') }}</button>
                            <select v-else-if="line.what === 'category'" v-model="line.category_id" class="field-input min-w-[9rem] flex-1" :aria-label="t('trade_schemes.fields.category')">
                                <option value="" disabled>{{ t('trade_schemes.scheme_form.choose_category') }}</option>
                                <option v-for="cat in look?.categories ?? []" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                            </select>
                            <div class="w-40">
                                <MoneyInput v-if="form.basis === 'value'" v-model="line.amount_minor" :currency="currency" :aria-label="t('trade_schemes.fields.target_amount')" />
                                <input v-else v-model="line.amount_text" class="field-input" inputmode="decimal" :placeholder="t('trade_schemes.fields.target_amount')" :aria-label="t('trade_schemes.fields.target_amount')" />
                            </div>
                            <AppButton variant="ghost" :icon="Trash2" :aria-label="t('trade_schemes.common.remove')" @click="removeLine(index)" />
                        </div>
                        <p v-if="lineProblem(line)" class="mt-1 text-[12.5px] text-muted">{{ lineProblem(line) }}</p>
                    </li>
                </ul>
                <div class="flex flex-wrap gap-2">
                    <AppButton variant="secondary" size="sm" :icon="Plus" @click="addLine()">{{ t('trade_schemes.target_form.add_line') }}</AppButton>
                    <AppButton variant="ghost" size="sm" :icon="Users" :disabled="!look?.dealers?.length" @click="addEveryDealer">{{ t('trade_schemes.target_form.add_every') }}</AppButton>
                </div>
                <p v-if="twice" class="mt-1 text-[12.5px] text-bad">{{ t('trade_schemes.target_form.twice') }}</p>
            </fieldset>

            <div v-if="picking !== null" class="print:hidden">
                <AppField v-slot="{ id }" :label="t('trade_schemes.target_form.find_item')">
                    <div class="relative">
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                        <input :id="id" v-model="itemSearch" type="search" class="field-input ps-9" maxlength="80" autocomplete="off" />
                    </div>
                </AppField>
                <ul v-if="found.length" class="mt-1 max-h-56 divide-y divide-line overflow-y-auto rounded-md border border-line">
                    <li v-for="row in found" :key="row.id">
                        <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="choose(row)">
                            <span class="flex-1">{{ row.name }}</span><span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.sku }}</span>
                        </button>
                    </li>
                </ul>
                <p v-else-if="itemSearch.trim()" class="mt-1 text-[12.5px] text-muted">{{ t('trade_schemes.scheme_form.no_items') }}</p>
            </div>

            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.note')" :error="firstError(errors, 'note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
            <ul v-if="serverErrors.length" class="rounded-md bg-bad-soft px-3 py-2 text-[13px] text-bad">
                <li v-for="(message, index) in serverErrors" :key="index">{{ message }}</li>
            </ul>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('trade_schemes.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="trade-schemes-target" :loading="saving" :disabled="!ready">{{ t('trade_schemes.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
