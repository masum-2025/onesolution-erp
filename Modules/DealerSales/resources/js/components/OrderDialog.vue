<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Search, ShoppingCart, Sparkles, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, lineAmount, milliToText, money, quantityToMilli } from '../lib';

/**
 * A primary order made or changed (draft or sent back): the dealer, the
 * warehouse it ships from, the day, and items at the dealer's own price
 * today (only items it has a price for). "Fill from suggested order" puts in
 * what the dealer should order to hold its stock norm days. Amounts show
 * while typing; the server prices and checks credit again when it is sent.
 * A new order carries an op_id, so a double tap on a slow network makes one.
 * Emits "saved" with the order.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    order: { type: Object, default: null },
    // A dealer chosen already ({ id, name }) and, from the suggested order, lines to start with.
    dealer: { type: Object, default: null },
    startLines: { type: Array, default: null },
});
const emit = defineEmits(['close', 'saved']);
const form = reactive({ dealer_id: '', dealer_name: '', warehouse_id: '', order_on: '', note: '', lines: [] });
const errors = ref({});
const saving = ref(false);
const look = ref(null);
const prices = ref([]);
const loadingPrices = ref(false);
const suggesting = ref(false);
const editing = computed(() => !!props.order);
const currency = computed(() => props.order?.currency ?? look.value?.currency ?? null);
let opId = newOpId();

watch(() => props.open, async (open) => {
    if (!open) return;
    const row = props.order;
    Object.assign(form, {
        dealer_id: row?.dealer_id ?? props.dealer?.id ?? '', dealer_name: row?.dealer_name ?? props.dealer?.name ?? '',
        warehouse_id: row?.warehouse_id ?? '', order_on: row?.order_on ?? localToday(), note: row?.note ?? '',
        lines: (row?.lines ?? props.startLines ?? []).map((line) => ({
            item_id: line.item_id, sku: line.sku, item_name: line.item_name,
            text: milliToText(line.quantity_milli ?? line.suggested_milli), price: line.unit_price_minor ?? null,
        })),
    });
    errors.value = {};
    dealerSearch.value = '';
    dealers.value = [];
    itemSearch.value = '';
    opId = newOpId();
    try {
        if (!look.value) look.value = (await props.api.lookups()).data;
        if (!form.warehouse_id && look.value.warehouses.length === 1) form.warehouse_id = look.value.warehouses[0].id;
    } catch (error) {
        toast.error(error.message);
    }
    loadPrices();
});

// The dealer's prices today: what may be ordered, and at what price.
async function loadPrices() {
    prices.value = [];
    if (!form.dealer_id) return;
    loadingPrices.value = true;
    try {
        prices.value = (await props.api.prices(form.dealer_id, { on: form.order_on || localToday() })).data;
        const byItem = Object.fromEntries(prices.value.map((row) => [row.item_id, row]));
        form.lines.forEach((line) => { line.price = byItem[line.item_id]?.net_price_minor ?? null; });
    } catch (error) {
        toast.error(error.message);
    } finally {
        loadingPrices.value = false;
    }
}
watch(() => form.order_on, (value, old) => { if (props.open && old && value) loadPrices(); });

// Dealer: found by name, number or phone among the dealers the person may see.
const dealerSearch = ref('');
const dealers = ref([]);
let dealerTyping;
watch(dealerSearch, (text) => {
    clearTimeout(dealerTyping);
    if (text.trim().length < 2) {
        dealers.value = [];
        return;
    }
    dealerTyping = setTimeout(async () => {
        try {
            dealers.value = (await props.api.dealers({ q: text.trim(), per_page: 10 })).data.filter((row) => row.status === 'active');
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function pickDealer(row) {
    Object.assign(form, { dealer_id: row.id, dealer_name: row.name, lines: [] });
    dealerSearch.value = '';
    dealers.value = [];
    loadPrices();
}

// Items: the dealer's priced items, found by SKU or name; each once.
const itemSearch = ref('');
const itemMatches = computed(() => {
    const text = itemSearch.value.trim().toLowerCase();
    if (!text) return [];
    const taken = new Set(form.lines.map((line) => line.item_id));
    return prices.value.filter((row) => !taken.has(row.item_id) && `${row.sku} ${row.item_name}`.toLowerCase().includes(text)).slice(0, 12);
});
function addItem(row) {
    form.lines.push({ item_id: row.item_id, sku: row.sku, item_name: row.item_name, text: '', price: row.net_price_minor });
    itemSearch.value = '';
}
const removeLine = (index) => form.lines.splice(index, 1);
const milli = (line) => quantityToMilli(line.text);
const amount = (line) => (milli(line) === null || line.price === null ? null : lineAmount(milli(line), line.price));
const total = computed(() => form.lines.reduce((sum, line) => sum + (amount(line) ?? 0), 0));

async function fillSuggested() {
    suggesting.value = true;
    try {
        const { data } = await props.api.suggested(form.dealer_id);
        if (!data.lines.length) {
            toast.info(t('dealer_sales.order.nothing_suggested'));
            return;
        }
        const byItem = Object.fromEntries(prices.value.map((row) => [row.item_id, row]));
        form.lines = data.lines.map((line) => ({ item_id: line.item_id, sku: line.sku, item_name: line.item_name, text: milliToText(line.suggested_milli), price: byItem[line.item_id]?.net_price_minor ?? line.unit_price_minor }));
        toast.success(t('dealer_sales.order.suggested_filled', { days: data.stock_norm_days }));
    } catch (error) {
        toast.error(error.message);
    } finally {
        suggesting.value = false;
    }
}

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        warehouse_id: form.warehouse_id, order_on: form.order_on, note: form.note.trim() || null,
        lines: form.lines.map((line) => ({ item_id: line.item_id, quantity_milli: milli(line) })),
    };
    try {
        const { data } = editing.value
            ? await props.api.updateOrder(props.order.id, { ...body, base_version: props.order.version })
            : await props.api.createOrder({ ...body, dealer_id: form.dealer_id, op_id: opId });
        toast.success(t('dealer_sales.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const ready = computed(() => form.dealer_id && form.warehouse_id && form.order_on && form.lines.length && form.lines.every((line) => milli(line) !== null));
</script>

<template>
    <AppDialog :open="open" :title="editing ? t('dealer_sales.order.edit') : t('dealer_sales.order.new')" :description="t('dealer_sales.order.dialog_text')" :icon="ShoppingCart" size="lg" @close="emit('close')">
        <form id="dealer-sales-order" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.dealer')" :error="firstError(errors, 'dealer_id')" class="sm:col-span-2">
                <p v-if="form.dealer_id" class="flex items-center gap-2 text-[13.5px]"><span class="font-medium">{{ form.dealer_name }}</span>
                    <button v-if="!editing && !dealer" type="button" class="text-brand hover:underline" @click="form.dealer_id = ''; form.dealer_name = ''; prices = []; form.lines = []">{{ t('dealer_sales.common.change') }}</button></p>
                <template v-else>
                    <input :id="id" v-model="dealerSearch" type="search" class="field-input" :placeholder="t('dealer_sales.list.find_dealer')" maxlength="100" autocomplete="off" />
                    <ul v-if="dealers.length" class="mt-1 divide-y divide-line rounded-md border border-line">
                        <li v-for="row in dealers" :key="row.id"><button type="button" class="w-full px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="pickDealer(row)">{{ row.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></button></li>
                    </ul>
                </template>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.warehouse')" :error="firstError(errors, 'warehouse_id')">
                <select :id="id" v-model="form.warehouse_id" class="field-input">
                    <option value="" disabled>{{ t('dealer_sales.order.pick_warehouse') }}</option>
                    <option v-for="row in look?.warehouses ?? []" :key="row.id" :value="row.id">{{ row.name }} ({{ row.code }})</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.order_on')" :error="firstError(errors, 'order_on')">
                <DateInput :id="id" v-model="form.order_on" />
            </AppField>

            <fieldset v-if="form.dealer_id" class="sm:col-span-2">
                <legend class="mb-1.5 flex w-full flex-wrap items-center gap-2 text-[13px] font-medium">
                    <span class="flex-1">{{ t('dealer_sales.order.items') }}</span>
                    <AppButton size="sm" variant="secondary" :icon="Sparkles" :loading="suggesting" @click="fillSuggested">{{ t('dealer_sales.order.fill_suggested') }}</AppButton>
                </legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('dealer_sales.order.items_hint') }}</p>
                <p v-if="firstError(errors, 'lines')" class="mb-2 text-[12.5px] text-bad">{{ firstError(errors, 'lines') }}</p>
                <ul class="space-y-2">
                    <li v-for="(line, index) in form.lines" :key="line.item_id" class="flex flex-wrap items-center gap-2 rounded-md border border-line p-3">
                        <span class="min-w-0 flex-1 text-[13.5px]"><span class="block font-medium">{{ line.item_name }}</span>
                            <span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span>
                            <span class="text-[12px] text-muted"> · {{ line.price === null ? t('dealer_sales.order.no_price') : t('dealer_sales.order.each', { price: money(line.price, currency) }) }}</span></span>
                        <AppField v-slot="{ id }" :label="t('dealer_sales.fields.quantity')" :error="firstError(errors, `lines.${index}.quantity_milli`, `lines.${index}.item_id`)" class="w-28">
                            <input :id="id" v-model="line.text" class="field-input tabular" inputmode="decimal" dir="ltr" autocomplete="off" :aria-invalid="(line.text.trim() !== '' && milli(line) === null) || undefined" />
                        </AppField>
                        <span class="w-28 text-end text-[13.5px] font-medium tabular-nums">{{ money(amount(line), currency) }}</span>
                        <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('dealer_sales.list.remove_item')" @click="removeLine(index)" />
                    </li>
                </ul>
                <p v-if="form.lines.length" class="mt-2 text-end text-[14px] font-semibold tabular-nums">{{ t('dealer_sales.order.total', { amount: money(total, currency) }) }}</p>
                <div class="relative mt-3">
                    <label class="relative block">
                        <span class="sr-only">{{ t('dealer_sales.order.find_item') }}</span>
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                        <input v-model="itemSearch" type="search" class="field-input ps-9" :placeholder="t('dealer_sales.order.find_item')" maxlength="80" autocomplete="off" :disabled="loadingPrices" />
                    </label>
                    <ul v-if="itemMatches.length" class="mt-1 max-h-56 divide-y divide-line overflow-y-auto rounded-md border border-line">
                        <li v-for="row in itemMatches" :key="row.item_id">
                            <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="addItem(row)">
                                <Plus class="size-4 text-brand" aria-hidden="true" /><span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.sku }}</span> <span class="flex-1">{{ row.item_name }}</span>
                                <span class="tabular-nums text-muted">{{ money(row.net_price_minor, row.currency) }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else-if="itemSearch.trim()" class="mt-1 text-[12.5px] text-muted">{{ t('dealer_sales.order.no_items') }}</p>
                    <p v-else-if="!loadingPrices && !prices.length" class="mt-1 text-[12.5px] text-muted">{{ t('dealer_sales.order.no_prices') }}</p>
                </div>
            </fieldset>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-order" :loading="saving" :disabled="!ready">{{ t('dealer_sales.order.save_draft') }}</AppButton>
        </template>
    </AppDialog>
</template>
