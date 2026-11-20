<script setup>
import { computed, ref, watch } from 'vue';
import { Plus, Trash2 } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * A back-to-back L/C's form: master L/C and supplier (only when opening),
 * number, bank, amount (the master's currency), purpose, usance, dates and
 * note; the purchase orders it pays for, picked from Procurement (of the
 * supplier) when it is on, or typed. Locked terms (amount, expiry, usance)
 * are greyed out where they change only by an amendment.
 */
const form = defineModel({ type: Object, required: true });
const props = defineProps({
    options: { type: Object, default: () => ({}) },
    lcs: { type: Array, default: () => [] }, // open master L/Cs to pick when opening
    making: { type: Boolean, default: false },
    termsLocked: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
});
const api = factoryApi(currentOrganization().id);
const master = computed(() => props.lcs.find((lc) => lc.id === form.value.lc_id) ?? null);
watch(master, (lc) => { if (lc && props.making) form.value.currency = lc.currency; });

// Procurement's orders of the supplier picked.
const orders = ref([]);
watch(() => [form.value.supplier_id, props.options.procurement_on], async ([supplier, on]) => {
    orders.value = [];
    if (!supplier || !on) return;
    try {
        orders.value = (await api.btbOptions({ supplier_id: supplier })).data.purchase_orders;
    } catch {
        orders.value = [];
    }
}, { immediate: true });
const picked = computed(() => new Set(form.value.purchase_orders.map((row) => row.po_id).filter(Boolean)));
function togglePo(po) {
    const rows = form.value.purchase_orders;
    const index = rows.findIndex((row) => row.po_id === po.id);
    if (index >= 0) rows.splice(index, 1);
    else rows.push({ po_id: po.id, reference: po.number });
}
const typed = ref('');
function addTyped() {
    const value = typed.value.trim();
    if (!value || form.value.purchase_orders.some((row) => row.reference === value)) return;
    form.value.purchase_orders.push({ po_id: null, reference: value });
    typed.value = '';
}
const removeRow = (index) => form.value.purchase_orders.splice(index, 1);
const error = (key) => props.errors[key]?.[0] ?? null;
</script>

<template>
    <div class="grid gap-3 sm:grid-cols-3">
        <template v-if="making">
            <AppField v-slot="{ id }" class="sm:col-span-3" :label="t('factory_erp.btb.master')" :error="error('lc_id')">
                <select :id="id" v-model="form.lc_id" class="field-input">
                    <option :value="null" disabled>{{ t('factory_erp.btb.pick_master') }}</option>
                    <option v-for="lc in lcs" :key="lc.id" :value="lc.id">{{ lc.number }} · {{ formatMoney({ amount: lc.amount_minor, currency: lc.currency }) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.btb.supplier')" :error="error('supplier_id')" :hint="t('factory_erp.btb.supplier_hint')">
                <select :id="id" v-model="form.supplier_id" class="field-input">
                    <option :value="null" disabled>{{ t('factory_erp.btb.pick_supplier') }}</option>
                    <option v-for="supplier in options.suppliers ?? []" :key="supplier.id" :value="supplier.id" :disabled="!supplier.is_active">{{ supplier.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('factory_erp.btb.opened_on')" :error="error('opened_on')">
                <DateInput :id="id" v-model="form.opened_on" />
            </AppField>
        </template>
        <AppField v-slot="{ id }" :label="t('factory_erp.btb.number')" :error="error('number')">
            <input :id="id" v-model="form.number" class="field-input font-mono" dir="ltr" maxlength="60" :disabled="disabled" placeholder="BTB-0001/26" />
        </AppField>
        <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.btb.bank')" :error="error('bank')">
            <input :id="id" v-model="form.bank" class="field-input" maxlength="150" :disabled="disabled" />
        </AppField>
        <AppField v-slot="{ id }" :label="t('factory_erp.btb.amount')" :error="error('amount_minor')" :hint="termsLocked ? t('factory_erp.btb.by_amendment') : ''">
            <MoneyInput :id="id" v-model="form.amount_minor" :currency="form.currency || master?.currency" :disabled="disabled || termsLocked" />
        </AppField>
        <AppField v-slot="{ id }" :label="t('factory_erp.btb.purpose')" :error="error('purpose')">
            <select :id="id" v-model="form.purpose" class="field-input" :disabled="disabled">
                <option v-for="purpose in options.purposes ?? []" :key="purpose" :value="purpose">{{ t(`factory_erp.btb.purposes.${purpose}`) }}</option>
            </select>
        </AppField>
        <AppField v-slot="{ id }" :label="t('factory_erp.btb.usance_days')" :hint="t('factory_erp.btb.usance_hint')" :error="error('usance_days')">
            <input :id="id" v-model.number="form.usance_days" inputmode="numeric" class="field-input tabular" dir="ltr" :disabled="disabled || termsLocked" />
        </AppField>
        <AppField v-slot="{ id }" :label="t('factory_erp.btb.expires_on')" :error="error('expires_on')">
            <DateInput :id="id" v-model="form.expires_on" :disabled="disabled || termsLocked" />
        </AppField>
        <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.btb.note')">
            <input :id="id" v-model="form.note" class="field-input" maxlength="500" :disabled="disabled" />
        </AppField>

        <fieldset class="sm:col-span-3">
            <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('factory_erp.btb.purchase_orders') }}</legend>
            <p class="mb-2 text-[12px] text-muted">{{ options.procurement_on ? t('factory_erp.btb.po_pick_text') : t('factory_erp.btb.po_typed_text') }}</p>
            <p v-if="error('purchase_orders')" class="mb-2 text-[12.5px] text-bad" role="alert">{{ error('purchase_orders') }}</p>
            <ul v-if="options.procurement_on && orders.length" class="mb-2 divide-y divide-line rounded-lg border border-line">
                <li v-for="po in orders" :key="po.id">
                    <label class="flex items-center gap-3 px-3 py-2 text-[13px]">
                        <input type="checkbox" class="size-4 accent-brand" :checked="picked.has(po.id)" :disabled="disabled" @change="togglePo(po)" />
                        <span class="font-mono font-medium" dir="ltr">{{ po.number }}</span>
                        <span class="ms-auto tabular text-muted">{{ formatMoney({ amount: po.total_minor, currency: po.currency }) }}</span>
                    </label>
                </li>
            </ul>
            <ul class="mb-2 flex flex-wrap gap-2">
                <li v-for="(row, index) in form.purchase_orders.filter((item) => !item.po_id)" :key="row.reference" class="inline-flex items-center gap-1 rounded-full bg-subtle px-3 py-1 text-[12.5px]">
                    <span class="font-mono" dir="ltr">{{ row.reference }}</span>
                    <button v-if="!disabled" type="button" class="text-muted hover:text-bad" :aria-label="t('factory_erp.btb.remove_po', { number: row.reference })" @click="removeRow(form.purchase_orders.indexOf(row))"><Trash2 class="size-3.5" /></button>
                </li>
            </ul>
            <div v-if="!disabled" class="flex gap-2">
                <input v-model="typed" class="field-input h-9 font-mono" dir="ltr" maxlength="60" :placeholder="t('factory_erp.btb.po_reference')" :aria-label="t('factory_erp.btb.po_reference')" @keydown.enter.prevent="addTyped" />
                <AppButton size="sm" :icon="Plus" :disabled="!typed.trim()" @click="addTyped">{{ t('factory_erp.btb.add_po') }}</AppButton>
            </div>
        </fieldset>
    </div>
</template>
