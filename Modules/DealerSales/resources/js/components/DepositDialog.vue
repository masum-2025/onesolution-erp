<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Landmark } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, MoneyInput, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, money } from '../lib';

/**
 * A security deposit entry for one dealer: received, refunded or forfeited,
 * the amount, the day (not later than today), how it was paid and a
 * reference. A refund or forfeit cannot be more than what is held (checked
 * here and again by the server). Entries are never changed; a wrong one is
 * undone with a reason. Carries an op_id, so sending twice records once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    dealer: { type: Object, default: null },
    look: { type: Object, default: null },
    balance: { type: Number, default: 0 },
    currency: { type: String, default: null },
});
const emit = defineEmits(['close', 'saved']);
const form = reactive({ kind: 'received', amount_minor: null, method: 'bank', reference: '', entry_on: '', note: '' });
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { kind: 'received', amount_minor: null, method: 'bank', reference: '', entry_on: localToday(), note: '' });
    errors.value = {};
    opId = newOpId();
});
const tooMuch = computed(() => form.kind !== 'received' && form.amount_minor !== null && form.amount_minor > props.balance);
const ready = computed(() => form.amount_minor > 0 && form.entry_on && !tooMuch.value && (form.kind === 'forfeited' || form.method));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.api.recordDeposit(props.dealer.id, {
            kind: form.kind, amount_minor: form.amount_minor, method: form.kind === 'forfeited' ? null : form.method,
            reference: form.reference.trim() || null, entry_on: form.entry_on, note: form.note.trim() || null, op_id: opId,
        });
        toast.success(t('dealer_sales.deposits.recorded'));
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
    <AppDialog :open="open" :title="t('dealer_sales.deposits.new')" :description="t('dealer_sales.deposits.dialog_text', { name: dealer?.name ?? '' })" :icon="Landmark" @close="emit('close')">
        <form id="dealer-sales-deposit" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.deposit_kind')" :error="firstError(errors, 'kind')">
                <select :id="id" v-model="form.kind" class="field-input">
                    <option v-for="kind in look?.deposit_kinds ?? ['received']" :key="kind" :value="kind">{{ t(`dealer_sales.deposit_kinds.${kind}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.amount')" :error="firstError(errors, 'amount_minor') || (tooMuch ? t('dealer_sales.deposits.too_much', { held: money(balance, currency) }) : '')" :hint="form.kind !== 'received' ? t('dealer_sales.deposits.held', { held: money(balance, currency) }) : ''">
                <MoneyInput :id="id" v-model="form.amount_minor" :currency="currency" />
            </AppField>
            <AppField v-if="form.kind !== 'forfeited'" v-slot="{ id }" :label="t('dealer_sales.fields.method')" :error="firstError(errors, 'method')">
                <select :id="id" v-model="form.method" class="field-input">
                    <option v-for="method in look?.deposit_methods ?? []" :key="method" :value="method">{{ t(`dealer_sales.deposit_methods.${method}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.entry_on')" :error="firstError(errors, 'entry_on')">
                <DateInput :id="id" v-model="form.entry_on" not-future />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.reference')" :error="firstError(errors, 'reference')" optional>
                <input :id="id" v-model="form.reference" class="field-input" maxlength="100" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-deposit" :loading="saving" :disabled="!ready">{{ t('dealer_sales.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
