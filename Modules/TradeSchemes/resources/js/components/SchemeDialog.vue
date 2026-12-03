<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Gift, Plus, Search, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, MoneyInput, TranslatedFields, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { bpToText, firstError, milliToText, money, percent, percentToBp, toMilli } from '../lib';

/**
 * A trade scheme made or changed (draft or sent back only): its name, kind
 * (slab discount, free goods, cash-back, combo), whether slabs count
 * quantity or value, who it is for (every dealer, a dealer kind and/or a
 * territory, or one dealer), the budget it spends from, its days, the items
 * or categories it counts (a combo needs at least two items, each with a
 * least quantity) and its slabs with the reward each gives. The discount
 * cap comes from the rule and is checked here and again by the server.
 * A new scheme carries an op_id, so sending twice makes it once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    scheme: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const look = ref(null);
const budgets = ref([]);
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

const blank = () => ({ name: {}, kind: 'slab_discount', basis: 'quantity', for: 'all', tier_id: '', territory_id: '', dealer_id: '', budget_id: '', starts_on: localToday(), ends_on: '', note: '', items: [], slabs: [] });
const form = reactive(blank());

const rewardOf = (slab) => (slab.cash_back_bp ? 'cash_back' : slab.free_item_id ? 'goods' : 'discount');
function fromScheme(row) {
    return {
        name: { ...(row.names ?? {}) }, kind: row.kind, basis: row.basis,
        for: row.dealer_id ? 'dealer' : (row.tier_id || row.territory_id ? 'group' : 'all'),
        tier_id: row.tier_id ?? '', territory_id: row.territory_id ?? '', dealer_id: row.dealer_id ?? '', budget_id: row.budget_id ?? '',
        starts_on: row.starts_on, ends_on: row.ends_on, note: row.note ?? '',
        items: (row.items ?? []).map((item) => ({
            mode: item.item_id ? 'item' : 'category', item_id: item.item_id, item_name: item.item_name, sku: item.sku,
            category_id: item.category_id ?? '', min_text: item.min_quantity_milli ? milliToText(item.min_quantity_milli) : '',
        })),
        slabs: (row.slabs ?? []).map((slab) => ({
            threshold_text: row.basis === 'quantity' ? milliToText(slab.threshold) : '', threshold_minor: row.basis === 'value' ? slab.threshold : null,
            reward: rewardOf(slab), pct_text: bpToText(slab.discount_bp ?? slab.cash_back_bp),
            free_item_id: slab.free_item_id, free_item_name: slab.free_item_name, free_text: slab.free_quantity_milli ? milliToText(slab.free_quantity_milli) : '', repeat: !!slab.repeat,
        })),
    };
}

watch(() => props.open, async (open) => {
    if (!open) return;
    Object.assign(form, props.scheme ? fromScheme(props.scheme) : blank());
    if (!form.slabs.length) addSlab();
    errors.value = {};
    opId = newOpId();
    try {
        const [lookups, active] = await Promise.all([look.value ? { data: look.value } : props.api.lookups(), props.api.budgets({ status: 'active', per_page: 100 })]);
        look.value = lookups.data;
        budgets.value = active.data;
    } catch (error) {
        toast.error(error.message);
    }
});
const currency = computed(() => look.value?.currency ?? props.scheme?.currency ?? null);
const maxBp = computed(() => (look.value?.max_discount_pct ?? 100) * 100);

// The reward a slab of this kind gives (a combo: % off or free goods).
const rewards = computed(() => ({ slab_discount: ['discount'], free_goods: ['goods'], cash_back: ['cash_back'], combo: ['discount', 'goods'] }[form.kind]));
watch(() => form.kind, () => {
    for (const slab of form.slabs) {
        if (!rewards.value.includes(slab.reward)) slab.reward = rewards.value[0];
    }
});
function addSlab() {
    form.slabs.push({ threshold_text: '', threshold_minor: null, reward: rewards.value?.[0] ?? 'discount', pct_text: '', free_item_id: null, free_item_name: '', free_text: '', repeat: false });
}
const removeSlab = (index) => form.slabs.splice(index, 1);
const removeItem = (index) => form.items.splice(index, 1);
function addCategory() {
    form.items.push({ mode: 'category', item_id: null, item_name: '', sku: '', category_id: '', min_text: '' });
}

// Items found by SKU or name: added to what the scheme counts, or chosen as a slab's free item.
const itemSearch = ref('');
const found = ref([]);
const picking = ref(null); // null = counted items; a number = that slab's free item
let typing;
watch(itemSearch, (text) => {
    clearTimeout(typing);
    if (!text.trim()) {
        found.value = [];
        return;
    }
    typing = setTimeout(async () => {
        try {
            const taken = new Set(picking.value === null ? form.items.map((row) => row.item_id) : []);
            found.value = (await props.api.items(text.trim())).data.filter((row) => !taken.has(row.id));
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function pickFor(target) {
    picking.value = target;
    itemSearch.value = '';
    found.value = [];
}
function choose(row) {
    if (picking.value === null) {
        form.items.push({ mode: 'item', item_id: row.id, item_name: row.name, sku: row.sku, category_id: '', min_text: '' });
    } else {
        Object.assign(form.slabs[picking.value], { free_item_id: row.id, free_item_name: row.name });
        picking.value = null;
    }
    itemSearch.value = '';
    found.value = [];
}

// What each slab will send, and what is still missing.
const thresholdOf = (slab) => (form.basis === 'quantity' ? toMilli(slab.threshold_text) : slab.threshold_minor);
function slabBody(slab) {
    const bp = slab.reward === 'goods' ? null : percentToBp(slab.pct_text);
    return {
        threshold: thresholdOf(slab),
        discount_bp: slab.reward === 'discount' ? bp : null,
        cash_back_bp: slab.reward === 'cash_back' ? bp : null,
        free_item_id: slab.reward === 'goods' ? slab.free_item_id : null,
        free_quantity_milli: slab.reward === 'goods' ? toMilli(slab.free_text) : null,
        repeat: slab.reward === 'goods' ? slab.repeat : false,
    };
}
function slabProblem(slab) {
    const body = slabBody(slab);
    if (!body.threshold) return t('trade_schemes.scheme_form.need_threshold');
    if (slab.reward === 'goods') return body.free_item_id && body.free_quantity_milli ? '' : t('trade_schemes.scheme_form.need_free');
    if (!body.discount_bp && !body.cash_back_bp) return t('trade_schemes.scheme_form.need_percent');
    if (slab.reward === 'discount' && body.discount_bp > maxBp.value) return t('trade_schemes.scheme_form.over_cap', { cap: percent(maxBp.value) });
    return '';
}
const thresholdsTwice = computed(() => {
    const seen = form.slabs.map(thresholdOf).filter(Boolean);
    return new Set(seen).size !== seen.length;
});
const itemsProblem = computed(() => {
    if (form.items.some((row) => row.mode === 'category' && !row.category_id)) return t('trade_schemes.scheme_form.need_category');
    if (form.kind !== 'combo') return '';
    if (form.items.length < 2 || form.items.some((row) => row.mode !== 'item' || !toMilli(row.min_text))) return t('trade_schemes.scheme_form.combo_items');
    return '';
});
const groupMissing = computed(() => form.for === 'group' && !form.tier_id && !form.territory_id);
const datesWrong = computed(() => form.ends_on && form.starts_on && form.ends_on < form.starts_on);
const ready = computed(() => form.name.en?.trim() && form.starts_on && form.ends_on && !datesWrong.value && form.slabs.length && form.slabs.every((slab) => !slabProblem(slab))
    && !thresholdsTwice.value && !itemsProblem.value && !groupMissing.value && (form.for !== 'dealer' || form.dealer_id));

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name, kind: form.kind, basis: form.basis,
        tier_id: form.for === 'group' ? form.tier_id || null : null,
        territory_id: form.for === 'group' ? form.territory_id || null : null,
        dealer_id: form.for === 'dealer' ? form.dealer_id : null,
        budget_id: form.budget_id || null, starts_on: form.starts_on, ends_on: form.ends_on, note: form.note.trim() || null,
        items: form.items.map((row) => ({ item_id: row.mode === 'item' ? row.item_id : null, category_id: row.mode === 'category' ? row.category_id : null, min_quantity_milli: toMilli(row.min_text) })),
        slabs: form.slabs.map(slabBody),
    };
    try {
        const { data } = props.scheme
            ? await props.api.updateScheme(props.scheme.id, { ...body, base_version: props.scheme.version })
            : await props.api.createScheme({ ...body, op_id: opId });
        toast.success(t('trade_schemes.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const kindOptions = computed(() => (look.value?.scheme_kinds ?? ['slab_discount', 'free_goods', 'cash_back', 'combo']).map((value) => ({ value, label: t(`trade_schemes.kinds.${value}`) })));
const basisOptions = computed(() => ['quantity', 'value'].map((value) => ({ value, label: t(`trade_schemes.bases.${value}`) })));
const forOptions = computed(() => ['all', 'group', 'dealer'].map((value) => ({ value, label: t(`trade_schemes.for_choice.${value}`) })));
const serverErrors = computed(() => Object.entries(errors.value).filter(([key]) => key.startsWith('slabs') || key.startsWith('items')).map(([, list]) => list[0]));
</script>

<template>
    <AppDialog :open="open" :title="t(scheme ? 'trade_schemes.scheme_form.edit_title' : 'trade_schemes.scheme_form.new_title')" :description="t('trade_schemes.scheme_form.text')" :icon="Gift" size="lg" @close="emit('close')">
        <form id="trade-schemes-scheme" class="space-y-5" novalidate @submit.prevent="save">
            <TranslatedFields v-model="form.name" :label="t('trade_schemes.fields.name')" required :maxlength="120" :errors="errors" />

            <AppField :label="t('trade_schemes.fields.kind')" :error="firstError(errors, 'kind')" :hint="t(`trade_schemes.kind_hints.${form.kind}`)">
                <AppSegmented v-model="form.kind" :options="kindOptions" :label="t('trade_schemes.fields.kind')" />
            </AppField>
            <AppField :label="t('trade_schemes.fields.basis')" :error="firstError(errors, 'basis')" :hint="t(`trade_schemes.basis_hints.${form.basis}`)">
                <AppSegmented v-model="form.basis" :options="basisOptions" :label="t('trade_schemes.fields.basis')" />
            </AppField>

            <fieldset class="space-y-3">
                <legend class="mb-1.5 text-[13px] font-medium">{{ t('trade_schemes.fields.for') }}</legend>
                <AppSegmented v-model="form.for" :options="forOptions" :label="t('trade_schemes.fields.for')" />
                <div v-if="form.for === 'group'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.tier')" :error="firstError(errors, 'tier_id')" optional>
                        <select :id="id" v-model="form.tier_id" class="field-input">
                            <option value="">{{ t('trade_schemes.scheme_form.any_tier') }}</option>
                            <option v-for="row in look?.tiers ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.territory')" :error="firstError(errors, 'territory_id')" optional>
                        <select :id="id" v-model="form.territory_id" class="field-input">
                            <option value="">{{ t('trade_schemes.scheme_form.any_territory') }}</option>
                            <option v-for="row in look?.territories ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </AppField>
                    <p v-if="groupMissing" class="text-[12.5px] text-bad sm:col-span-2">{{ t('trade_schemes.scheme_form.need_group') }}</p>
                </div>
                <AppField v-else-if="form.for === 'dealer'" v-slot="{ id }" :label="t('trade_schemes.fields.dealer')" :error="firstError(errors, 'dealer_id')">
                    <select :id="id" v-model="form.dealer_id" class="field-input">
                        <option value="" disabled>{{ t('trade_schemes.scheme_form.choose_dealer') }}</option>
                        <option v-for="row in look?.dealers ?? []" :key="row.id" :value="row.id">{{ row.name }} ({{ row.number }})</option>
                    </select>
                </AppField>
            </fieldset>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.starts_on')" :error="firstError(errors, 'starts_on')">
                    <DateInput :id="id" v-model="form.starts_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.ends_on')" :error="firstError(errors, 'ends_on') || (datesWrong ? t('trade_schemes.scheme_form.dates_wrong') : '')">
                    <DateInput :id="id" v-model="form.ends_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.budget')" :error="firstError(errors, 'budget_id')" optional>
                    <select :id="id" v-model="form.budget_id" class="field-input">
                        <option value="">{{ t('trade_schemes.scheme_form.no_budget') }}</option>
                        <option v-for="row in budgets" :key="row.id" :value="row.id">{{ row.name }} · {{ t('trade_schemes.budgets.left_short', { left: money(row.left_minor, row.currency) }) }}</option>
                    </select>
                </AppField>
            </div>

            <fieldset>
                <legend class="mb-1 text-[13px] font-medium">{{ t('trade_schemes.scheme_form.items') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t(form.kind === 'combo' ? 'trade_schemes.scheme_form.items_combo_hint' : 'trade_schemes.scheme_form.items_hint') }}</p>
                <ul v-if="form.items.length" class="mb-2 space-y-2">
                    <li v-for="(row, index) in form.items" :key="index" class="flex flex-wrap items-end gap-2 rounded-md border border-line p-2">
                        <span v-if="row.mode === 'item'" class="min-w-[10rem] flex-1 text-[13.5px]">{{ row.item_name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.sku }}</span></span>
                        <select v-else v-model="row.category_id" class="field-input min-w-[10rem] flex-1" :aria-label="t('trade_schemes.fields.category')">
                            <option value="" disabled>{{ t('trade_schemes.scheme_form.choose_category') }}</option>
                            <option v-for="cat in look?.categories ?? []" :key="cat.id" :value="cat.id">{{ cat.name }}</option>
                        </select>
                        <input v-model="row.min_text" class="field-input w-32" inputmode="decimal" :placeholder="t('trade_schemes.scheme_form.min_qty')" :aria-label="t('trade_schemes.scheme_form.min_qty')" />
                        <AppButton variant="ghost" :icon="Trash2" :aria-label="t('trade_schemes.common.remove')" @click="removeItem(index)" />
                    </li>
                </ul>
                <div class="flex flex-wrap gap-2">
                    <AppButton variant="secondary" size="sm" :icon="Search" @click="pickFor(null)">{{ t('trade_schemes.scheme_form.add_item') }}</AppButton>
                    <AppButton v-if="form.kind !== 'combo'" variant="ghost" size="sm" :icon="Plus" @click="addCategory">{{ t('trade_schemes.scheme_form.add_category') }}</AppButton>
                </div>
                <p v-if="itemsProblem" class="mt-1 text-[12.5px] text-bad">{{ itemsProblem }}</p>
            </fieldset>

            <fieldset>
                <legend class="mb-1 text-[13px] font-medium">{{ t('trade_schemes.scheme_form.slabs') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('trade_schemes.scheme_form.slabs_hint', { cap: percent(maxBp) }) }}</p>
                <ul class="space-y-2">
                    <li v-for="(slab, index) in form.slabs" :key="index" class="rounded-md border border-line p-3">
                        <div class="flex flex-wrap items-end gap-2">
                            <AppField v-slot="{ id }" :label="t(form.basis === 'quantity' ? 'trade_schemes.scheme_form.from_qty' : 'trade_schemes.scheme_form.from_value')" class="w-40">
                                <input v-if="form.basis === 'quantity'" :id="id" v-model="slab.threshold_text" class="field-input" inputmode="decimal" />
                                <MoneyInput v-else :id="id" v-model="slab.threshold_minor" :currency="currency" />
                            </AppField>
                            <AppField v-if="rewards.length > 1" v-slot="{ id }" :label="t('trade_schemes.scheme_form.reward')" class="w-36">
                                <select :id="id" v-model="slab.reward" class="field-input">
                                    <option v-for="value in rewards" :key="value" :value="value">{{ t(`trade_schemes.rewards.${value}`) }}</option>
                                </select>
                            </AppField>
                            <AppField v-if="slab.reward !== 'goods'" v-slot="{ id }" :label="t(`trade_schemes.rewards.${slab.reward}_pct`)" class="w-28">
                                <input :id="id" v-model="slab.pct_text" class="field-input" inputmode="decimal" placeholder="%" />
                            </AppField>
                            <template v-else>
                                <div class="min-w-[10rem] flex-1">
                                    <span class="mb-1 block text-[13px] font-medium">{{ t('trade_schemes.fields.free_item') }}</span>
                                    <button type="button" class="field-input text-start" @click="pickFor(index)">{{ slab.free_item_name || t('trade_schemes.scheme_form.choose_free') }}</button>
                                </div>
                                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.free_qty')" class="w-28">
                                    <input :id="id" v-model="slab.free_text" class="field-input" inputmode="decimal" />
                                </AppField>
                                <label class="flex items-center gap-2 pb-2 text-[13px]"><input v-model="slab.repeat" type="checkbox" /> {{ t('trade_schemes.scheme_form.repeat') }}</label>
                            </template>
                            <AppButton v-if="form.slabs.length > 1" variant="ghost" :icon="Trash2" :aria-label="t('trade_schemes.common.remove')" @click="removeSlab(index)" />
                        </div>
                        <p v-if="slabProblem(slab)" class="mt-1 text-[12.5px] text-muted">{{ slabProblem(slab) }}</p>
                    </li>
                </ul>
                <AppButton class="mt-2" variant="ghost" size="sm" :icon="Plus" @click="addSlab">{{ t('trade_schemes.scheme_form.add_slab') }}</AppButton>
                <p v-if="thresholdsTwice" class="mt-1 text-[12.5px] text-bad">{{ t('trade_schemes.scheme_form.threshold_twice') }}</p>
            </fieldset>

            <div class="print:hidden">
                <AppField v-slot="{ id }" :label="t(picking === null ? 'trade_schemes.scheme_form.find_item' : 'trade_schemes.scheme_form.find_free')" optional>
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
            <AppButton variant="primary" type="submit" form="trade-schemes-scheme" :loading="saving" :disabled="!ready">{{ t('trade_schemes.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
