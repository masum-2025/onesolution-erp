<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Wallet } from 'lucide-vue-next';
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
 * Asking to pay a student cash from the donor's fund (a stipend). It is paid
 * only when someone else approves it; never more than the fund holds.
 */
const props = defineProps({ open: Boolean, award: { type: Object, default: null }, balance: { type: Number, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const form = reactive({ amount_minor: null, amount_bad: false, method: 'cash', reference: '', paid_on: '', note: '', op_id: '' });
const errors = ref({});
const saving = ref(false);
watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { amount_minor: null, amount_bad: false, method: 'cash', reference: '', paid_on: setup.today.value, note: '', op_id: newOpId() });
    errors.value = {};
});
const over = computed(() => props.balance !== null && form.amount_minor > props.balance);
const ready = computed(() => !form.amount_bad && form.amount_minor > 0 && !over.value && form.paid_on && (form.method === 'cash' || form.reference.trim()));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await api.requestStipend({
            award_id: props.award.id, amount_minor: form.amount_minor, method: form.method, reference: form.reference.trim() || null,
            paid_on: form.paid_on, note: form.note.trim() || null, op_id: form.op_id,
        });
        toast.success(t('education_fees.stipends.asked'));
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
    <AppDialog :open="open" :title="t('education_fees.stipends.title', { name: award?.student?.name ?? '' })" :description="t('education_fees.stipends.text')" :icon="Wallet" @close="emit('close')">
        <form id="fee-stipend" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('education_fees.stipends.amount')" :hint="balance !== null ? t('education_fees.stipends.fund_holds', { amount: setup.money(balance) }) : ''"
                :error="(form.amount_bad ? t('education_fees.counter.amount_invalid') : over ? t('education_fees.stipends.too_much') : null) ?? errors.amount_minor?.[0] ?? null">
                <MoneyInput :id="id" v-model="form.amount_minor" v-model:invalid="form.amount_bad" :currency="setup.currency.value" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.stipends.paid_on')" :error="errors.paid_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.paid_on" />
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
            <AppButton variant="primary" type="submit" form="fee-stipend" :loading="saving" :disabled="!ready">{{ t('education_fees.stipends.ask') }}</AppButton>
        </template>
    </AppDialog>
</template>
