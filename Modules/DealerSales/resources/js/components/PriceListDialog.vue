<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Plus, Search, Tags, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, MoneyInput, TranslatedFields, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, percent } from '../lib';

/**
 * A price list made or changed: its name in each language, who it is for
 * (every dealer; a tier and / or a territory; or one dealer alone), its
 * dates, and its items with list price, dealer price and retail price (MRP).
 * The trade discount and the dealer's margin show while typing; the server
 * checks the prices again. A new list carries an op_id, so sending it twice
 * on a slow network makes one list. Emits "saved" with the list.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    list: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const form = reactive({ name: {}, for: 'all', tier_id: '', territory_id: '', dealer_id: '', dealer_name: '', starts_on: '', ends_on: '', note: '', lines: [] });
const errors = ref({});
const saving = ref(false);
const look = ref(null);
const network = ref(null);
const editing = computed(() => !!props.list);
const currency = computed(() => props.list?.currency ?? look.value?.currency ?? null);
let opId = newOpId();

watch(() => props.open, async (open) => {
    if (!open) return;
    const row = props.list;
    Object.assign(form, {
        name: { ...(row?.names ?? {}) }, for: row?.for ?? 'all', tier_id: row?.tier_id ?? '', territory_id: row?.territory_id ?? '',
        dealer_id: row?.dealer_id ?? '', dealer_name: row?.dealer_name ?? '', starts_on: row?.starts_on ?? localToday(), ends_on: row?.ends_on ?? '', note: row?.note ?? '',
        lines: (row?.lines ?? []).map((line) => ({ ...line })),
    });
    errors.value = {};
    dealerSearch.value = '';
    dealers.value = [];
    opId = newOpId();
    try {
        const [sales, net] = await Promise.all([look.value ? null : props.api.lookups(), network.value ? null : props.api.networkLookups().catch(() => null)]);
        if (sales) look.value = sales.data;
        if (net) network.value = net.data;
    } catch (error) {
        toast.error(error.message);
    }
});

const territories = computed(() => [...(network.value?.territories ?? [])].sort((a, b) => a.code.localeCompare(b.code)));
const forOptions = computed(() => ['all', 'group', 'dealer'].map((key) => ({ value: key, label: t(`dealer_sales.list.for_${key}`) })));

// One dealer: found by name, number or phone among the dealers the person may see.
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
            dealers.value = (await props.api.dealers({ q: text.trim(), per_page: 10 })).data.filter((row) => row.status !== 'closed');
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function pickDealer(row) {
    form.dealer_id = row.id;
    form.dealer_name = row.name;
    dealerSearch.value = '';
    dealers.value = [];
}

// Items: found by SKU, name or barcode; each item once.
const itemSearch = ref('');
const items = ref([]);
let itemTyping;
watch(itemSearch, (text) => {
    clearTimeout(itemTyping);
    if (!text.trim()) {
        items.value = [];
        return;
    }
    itemTyping = setTimeout(async () => {
        try {
            const taken = new Set(form.lines.map((line) => line.item_id));
            items.value = (await props.api.items(text.trim())).data.filter((row) => !taken.has(row.id));
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function addItem(row) {
    form.lines.push({ item_id: row.id, sku: row.sku, item_name: row.name, list_price_minor: row.sale_price_minor, dealer_price_minor: null, retail_price_minor: row.sale_price_minor });
    itemSearch.value = '';
    items.value = [];
}
const removeLine = (index) => form.lines.splice(index, 1);
const share = (part, whole) => (part === null || !whole ? null : Math.floor((part * 10000) / whole));
const discount = (line) => (line.list_price_minor === null || line.dealer_price_minor === null ? null : share(line.list_price_minor - line.dealer_price_minor, line.list_price_minor));
const margin = (line) => (line.retail_price_minor === null || line.dealer_price_minor === null ? null : share(line.retail_price_minor - line.dealer_price_minor, line.retail_price_minor));
const linesReady = computed(() => form.lines.every((line) => line.list_price_minor !== null && line.dealer_price_minor !== null));

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: Object.fromEntries(Object.entries(form.name).filter(([, value]) => value?.trim()).map(([key, value]) => [key, value.trim()])),
        tier_id: form.for === 'group' ? form.tier_id || null : null,
        territory_id: form.for === 'group' ? form.territory_id || null : null,
        dealer_id: form.for === 'dealer' ? form.dealer_id || null : null,
        starts_on: form.starts_on, ends_on: form.ends_on || null, note: form.note.trim() || null,
        lines: form.lines.map((line) => ({ item_id: line.item_id, list_price_minor: line.list_price_minor, dealer_price_minor: line.dealer_price_minor, retail_price_minor: line.retail_price_minor })),
    };
    try {
        const { data } = editing.value
            ? await props.api.updatePriceList(props.list.id, { ...body, base_version: props.list.version })
            : await props.api.createPriceList({ ...body, op_id: opId });
        toast.success(t('dealer_sales.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const groupMissing = computed(() => form.for === 'group' && !form.tier_id && !form.territory_id);
const ready = computed(() => form.name.en?.trim() && form.starts_on && linesReady.value && !groupMissing.value && (form.for !== 'dealer' || form.dealer_id));
</script>

<template>
    <AppDialog :open="open" :title="editing ? t('dealer_sales.list.edit') : t('dealer_sales.list.new')" :description="t('dealer_sales.list.dialog_text')" :icon="Tags" size="lg" @close="emit('close')">
        <form id="dealer-sales-price-list" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.name" :label="t('dealer_sales.fields.name')" required :maxlength="120" :errors="errors" />
            </div>
            <fieldset class="sm:col-span-2">
                <legend class="mb-1.5 text-[13px] font-medium">{{ t('dealer_sales.fields.for') }}</legend>
                <AppSegmented v-model="form.for" :options="forOptions" :label="t('dealer_sales.fields.for')" />
            </fieldset>
            <template v-if="form.for === 'group'">
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.tier')" :error="firstError(errors, 'tier_id')">
                    <select :id="id" v-model="form.tier_id" class="field-input">
                        <option value="">{{ t('dealer_sales.list.any_tier') }}</option>
                        <option v-for="row in network?.tiers ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.territory')" :error="firstError(errors, 'territory_id')">
                    <select :id="id" v-model="form.territory_id" class="field-input">
                        <option value="">{{ t('dealer_sales.list.any_territory') }}</option>
                        <option v-for="row in territories" :key="row.id" :value="row.id">{{ row.name }} ({{ row.code }})</option>
                    </select>
                </AppField>
                <p v-if="groupMissing" class="text-[12.5px] text-muted sm:col-span-2">{{ t('dealer_sales.list.group_hint') }}</p>
            </template>
            <AppField v-else-if="form.for === 'dealer'" v-slot="{ id }" :label="t('dealer_sales.fields.dealer')" :error="firstError(errors, 'dealer_id')" class="sm:col-span-2">
                <p v-if="form.dealer_id" class="mb-2 flex items-center gap-2 text-[13.5px]"><span class="font-medium">{{ form.dealer_name }}</span>
                    <button type="button" class="text-brand hover:underline" @click="form.dealer_id = ''; form.dealer_name = ''">{{ t('dealer_sales.common.change') }}</button></p>
                <template v-else>
                    <input :id="id" v-model="dealerSearch" type="search" class="field-input" :placeholder="t('dealer_sales.list.find_dealer')" maxlength="100" autocomplete="off" />
                    <ul v-if="dealers.length" class="mt-1 divide-y divide-line rounded-md border border-line">
                        <li v-for="row in dealers" :key="row.id"><button type="button" class="w-full px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="pickDealer(row)">{{ row.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></button></li>
                    </ul>
                </template>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.starts_on')" :error="firstError(errors, 'starts_on')">
                <DateInput :id="id" v-model="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.ends_on')" :error="firstError(errors, 'ends_on')" optional>
                <DateInput :id="id" v-model="form.ends_on" :min="form.starts_on" />
            </AppField>

            <fieldset class="sm:col-span-2">
                <legend class="mb-1.5 text-[13px] font-medium">{{ t('dealer_sales.list.items') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('dealer_sales.list.items_hint', { currency: currency ?? '' }) }}</p>
                <p v-if="firstError(errors, 'lines')" class="mb-2 text-[12.5px] text-bad">{{ firstError(errors, 'lines') }}</p>
                <ul class="space-y-3">
                    <li v-for="(line, index) in form.lines" :key="line.item_id" class="rounded-md border border-line p-3">
                        <div class="mb-2 flex items-center gap-2">
                            <span class="min-w-0 flex-1 text-[13.5px] font-medium"><span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span> {{ line.item_name }}</span>
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('dealer_sales.list.remove_item')" @click="removeLine(index)" />
                        </div>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.list_price')" :error="firstError(errors, `lines.${index}.list_price_minor`, `lines.${index}.item_id`)">
                                <MoneyInput :id="id" v-model="line.list_price_minor" :currency="currency" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.dealer_price')" :error="firstError(errors, `lines.${index}.dealer_price_minor`)" :hint="discount(line) !== null ? t('dealer_sales.list.discount_is', { pct: percent(discount(line)) }) : ''">
                                <MoneyInput :id="id" v-model="line.dealer_price_minor" :currency="currency" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.retail_price')" :error="firstError(errors, `lines.${index}.retail_price_minor`)" :hint="margin(line) !== null ? t('dealer_sales.list.margin_is', { pct: percent(margin(line)) }) : ''" optional>
                                <MoneyInput :id="id" v-model="line.retail_price_minor" :currency="currency" />
                            </AppField>
                        </div>
                    </li>
                </ul>
                <div class="relative mt-3">
                    <label class="relative block">
                        <span class="sr-only">{{ t('dealer_sales.list.find_item') }}</span>
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                        <input v-model="itemSearch" type="search" class="field-input ps-9" :placeholder="t('dealer_sales.list.find_item')" maxlength="80" autocomplete="off" />
                    </label>
                    <ul v-if="items.length" class="mt-1 max-h-56 divide-y divide-line overflow-y-auto rounded-md border border-line">
                        <li v-for="row in items" :key="row.id">
                            <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="addItem(row)">
                                <Plus class="size-4 text-brand" aria-hidden="true" /><span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.sku }}</span> {{ row.name }}
                            </button>
                        </li>
                    </ul>
                    <p v-else-if="itemSearch.trim()" class="mt-1 text-[12.5px] text-muted">{{ t('dealer_sales.list.no_items') }}</p>
                </div>
            </fieldset>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-price-list" :loading="saving" :disabled="!ready">{{ t('dealer_sales.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
