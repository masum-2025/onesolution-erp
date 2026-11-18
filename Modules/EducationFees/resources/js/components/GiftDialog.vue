<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { HandCoins } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { newOpId } from '../lib';

/**
 * Money a donor gives into their fund: amount, how it came (cash, bank,
 * mobile with its reference) and the day. One op id per opening, so a
 * second tap of "Save" is the same gift.
 */
const props = defineProps({ open: Boolean, donor: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const form = reactive({ amount_minor: null, amount_bad: false, method: 'cash', reference: '', moved_on: '', note: '', op_id: '' });
const errors = ref({});
const saving = ref(false);
watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { amount_minor: null, amount_bad: false, method: 'cash', reference: '', moved_on: setup.today.value, note: '', op_id: newOpId() });
    errors.value = {};
});
const ready = computed(() => !form.amount_bad && form.amount_minor > 0 && form.moved_on && (form.method === 'cash' || form.reference.trim()));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await api.gift(props.donor.id, {
            amount_minor: form.amount_minor, method: form.method, reference: form.reference.trim() || null, moved_on: form.moved_on, note: form.note.trim() || null, op_id: form.op_id,
        });
        toast.success(t('education_fees.donors.gift_saved', { balance: setup.money(data.balance_minor) }));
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
    <AppDialog :open="open" :title="t('education_fees.donors.gift_title', { name: donor?.name ?? '' })" :description="t('education_fees.donors.gift_text')" :icon="HandCoins" @close="emit('close')">
        <form id="fee-gift" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('education_fees.donors.amount')" :error="(form.amount_bad ? t('education_fees.counter.amount_invalid') : null) ?? errors.amount_minor?.[0] ?? null">
                <MoneyInput :id="id" v-model="form.amount_minor" v-model:invalid="form.amount_bad" :currency="setup.currency.value" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.received_on')" :error="errors.moved_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.moved_on" :max="setup.today.value" />
            </AppField>
            <AppField :label="t('education_fees.donors.method')" class="sm:col-span-2">
                <AppSegmented v-model="form.method" :label="t('education_fees.donors.method')" :options="['cash', 'bank', 'mobile'].map((value) => ({ value, label: t(`education_fees.methods.${value}`) }))" />
            </AppField>
            <AppField v-if="form.method !== 'cash'" v-slot="{ id }" :label="t('education_fees.donors.reference')" class="sm:col-span-2" :error="errors.reference?.[0] ?? null">
                <input :id="id" v-model="form.reference" class="field-input" maxlength="80" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.note')" class="sm:col-span-2" :error="errors.note?.[0] ?? null">
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="fee-gift" :loading="saving" :disabled="!ready">{{ t('education_fees.donors.gift_save') }}</AppButton>
        </template>
    </AppDialog>
</template>
