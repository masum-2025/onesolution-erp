<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { HandCoins } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, MoneyInput, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError } from '../lib';

/**
 * Money collected from a dealer: the dealer (found by name, number or
 * phone, or given), how it was paid (the ways the company allows), the
 * amount and the day (not later than today). A cheque needs its bank,
 * number and date; a wallet payment its provider and transaction id; a bank
 * deposit its slip number. Carries an op_id, so sending twice records once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    look: { type: Object, default: null },
    // A dealer chosen already ({ id, name }).
    dealer: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const methods = computed(() => props.look?.collection_methods ?? ['cash']);
const blank = () => ({
    dealer_id: props.dealer?.id ?? '', dealer_name: props.dealer?.name ?? '', method: methods.value[0] ?? 'cash', amount_minor: null,
    collected_on: localToday(), reference: '', bank_name: '', cheque_no: '', cheque_date: localToday(), mfs_provider: props.look?.mfs_providers?.[0] ?? '', note: '',
});
const form = reactive(blank());
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, blank());
    errors.value = {};
    dealerSearch.value = '';
    opId = newOpId();
});

// Dealer: found among the dealers the person may see (active ones).
const dealerSearch = ref('');
const dealers = ref([]);
let typing;
watch(dealerSearch, (text) => {
    clearTimeout(typing);
    if (text.trim().length < 2) {
        dealers.value = [];
        return;
    }
    typing = setTimeout(async () => {
        try {
            dealers.value = (await props.api.dealers({ q: text.trim(), per_page: 10 })).data.filter((row) => row.status === 'active');
        } catch (error) {
            toast.error(error.message);
        }
    }, 300);
});
function pickDealer(row) {
    Object.assign(form, { dealer_id: row.id, dealer_name: row.name });
    dealerSearch.value = '';
    dealers.value = [];
}

const ready = computed(() => {
    if (!form.dealer_id || !(form.amount_minor > 0) || !form.collected_on) return false;
    if (form.method === 'cheque') return !!(form.bank_name.trim() && form.cheque_no.trim() && form.cheque_date);
    if (form.method === 'mfs') return !!(form.mfs_provider && form.reference.trim());
    if (form.method === 'bank_deposit') return !!form.reference.trim();
    return true;
});

async function save() {
    saving.value = true;
    errors.value = {};
    const cheque = form.method === 'cheque';
    try {
        const { data } = await props.api.recordCollection({
            dealer_id: form.dealer_id, method: form.method, amount_minor: form.amount_minor, collected_on: form.collected_on,
            reference: form.reference.trim() || null,
            bank_name: cheque ? form.bank_name.trim() : null, cheque_no: cheque ? form.cheque_no.trim() : null, cheque_date: cheque ? form.cheque_date : null,
            mfs_provider: form.method === 'mfs' ? form.mfs_provider : null,
            note: form.note.trim() || null, op_id: opId,
        });
        toast.success(t(cheque ? 'dealer_sales.collections.recorded_cheque' : 'dealer_sales.collections.recorded'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('dealer_sales.collections.new')" :description="t('dealer_sales.collections.dialog_text')" :icon="HandCoins" @close="emit('close')">
        <form id="dealer-sales-collection" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.dealer')" :error="firstError(errors, 'dealer_id')" class="sm:col-span-2">
                <p v-if="form.dealer_id" class="flex items-center gap-2 text-[13.5px]"><span class="font-medium">{{ form.dealer_name }}</span>
                    <button v-if="!dealer" type="button" class="text-brand hover:underline" @click="form.dealer_id = ''; form.dealer_name = ''">{{ t('dealer_sales.common.change') }}</button></p>
                <template v-else>
                    <input :id="id" v-model="dealerSearch" type="search" class="field-input" :placeholder="t('dealer_sales.list.find_dealer')" maxlength="100" autocomplete="off" />
                    <ul v-if="dealers.length" class="mt-1 divide-y divide-line rounded-md border border-line">
                        <li v-for="row in dealers" :key="row.id"><button type="button" class="w-full px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="pickDealer(row)">{{ row.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></button></li>
                    </ul>
                </template>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.method')" :error="firstError(errors, 'method')">
                <select :id="id" v-model="form.method" class="field-input">
                    <option v-for="method in methods" :key="method" :value="method">{{ t(`dealer_sales.collection_methods.${method}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.amount')" :error="firstError(errors, 'amount_minor')">
                <MoneyInput :id="id" v-model="form.amount_minor" :currency="look?.currency" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.collected_on')" :error="firstError(errors, 'collected_on')">
                <DateInput :id="id" v-model="form.collected_on" not-future />
            </AppField>

            <template v-if="form.method === 'cheque'">
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.bank_name')" :error="firstError(errors, 'bank_name')">
                    <input :id="id" v-model="form.bank_name" class="field-input" maxlength="100" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.cheque_no')" :error="firstError(errors, 'cheque_no')">
                    <input :id="id" v-model="form.cheque_no" class="field-input" maxlength="40" dir="ltr" inputmode="numeric" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.cheque_date')" :error="firstError(errors, 'cheque_date')" :hint="t('dealer_sales.collections.cheque_date_hint')">
                    <DateInput :id="id" v-model="form.cheque_date" />
                </AppField>
            </template>
            <AppField v-if="form.method === 'mfs'" v-slot="{ id }" :label="t('dealer_sales.fields.mfs_provider')" :error="firstError(errors, 'mfs_provider')">
                <select :id="id" v-model="form.mfs_provider" class="field-input">
                    <option v-for="provider in look?.mfs_providers ?? []" :key="provider" :value="provider">{{ provider }}</option>
                </select>
            </AppField>
            <AppField v-if="form.method !== 'cheque'" v-slot="{ id }" :label="t(`dealer_sales.collections.reference_${form.method}`)" :error="firstError(errors, 'reference')" :optional="form.method === 'cash'">
                <input :id="id" v-model="form.reference" class="field-input" maxlength="100" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-collection" :loading="saving" :disabled="!ready">{{ t('dealer_sales.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
