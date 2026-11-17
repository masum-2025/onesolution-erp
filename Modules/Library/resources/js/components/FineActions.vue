<script setup>
import { ref } from 'vue';
import { Ban, Banknote, ReceiptText } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, confirmAction, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';

/**
 * What can be done with a fine that is still due: take it at the desk
 * (cash, bank or mobile money), put it on the student's fee bill (Fees on),
 * or waive it with a reason (library.waive). Each is done once.
 */
const props = defineProps({ fine: { type: Object, required: true }, student: Boolean });
const emit = defineEmits(['changed']);
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const busy = ref('');
const collecting = ref(false);
const method = ref('cash');
const waiving = ref(false);
const reason = ref('');
const reasonError = ref('');

const amount = () => formatMoney({ amount: props.fine.amount_minor, currency: props.fine.currency });

async function run(key, action, done) {
    busy.value = key;
    try {
        await action();
        toast.success(done);
        emit('changed');
        return true;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('library.conflict') : error.message);
        if (error.code === 'version_conflict') emit('changed');
        return false;
    } finally {
        busy.value = '';
    }
}

async function collect() {
    if (await run('collect', () => api.collect(props.fine.id, method.value, props.fine.version), t('library.fines.collected', { amount: amount() }))) collecting.value = false;
}
async function bill() {
    const yes = await confirmAction({ title: t('library.fines.bill_title'), message: t('library.fines.bill_text', { amount: amount() }), confirmLabel: t('library.fines.bill') });
    if (yes) run('bill', () => api.bill(props.fine.id), t('library.fines.billed'));
}
async function waive() {
    reasonError.value = reason.value.trim().length < 3 ? t('library.fines.reason_short') : '';
    if (reasonError.value) return;
    if (await run('waive', () => api.waive(props.fine.id, reason.value.trim(), props.fine.version), t('library.fines.waived'))) {
        waiving.value = false;
        reason.value = '';
    }
}
</script>

<template>
    <div v-if="fine.status === 'due' && (setup.can('desk') || setup.can('waive'))" class="flex flex-wrap gap-1.5">
        <AppButton v-if="setup.can('desk')" size="sm" variant="primary" :icon="Banknote" @click="collecting = true">{{ t('library.fines.collect') }}</AppButton>
        <AppButton v-if="setup.can('desk') && student && setup.on('education_fees')" size="sm" :icon="ReceiptText" :loading="busy === 'bill'" @click="bill">{{ t('library.fines.bill') }}</AppButton>
        <AppButton v-if="setup.can('waive')" size="sm" variant="ghost" :icon="Ban" @click="waiving = true">{{ t('library.fines.waive') }}</AppButton>

        <AppDialog :open="collecting" confirm size="sm" :icon="Banknote" :title="t('library.fines.collect_title', { amount: amount() })" @close="collecting = false">
            <AppSegmented v-model="method" block :label="t('library.fines.method')" :options="['cash', 'bank', 'mobile'].map((value) => ({ value, label: t(`library.methods.${value}`) }))" />
            <template #footer>
                <AppButton @click="collecting = false">{{ t('library.actions.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy === 'collect'" @click="collect">{{ t('library.fines.collect') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="waiving" confirm size="sm" tone="warn" :icon="Ban" :title="t('library.fines.waive_title', { amount: amount() })" :description="t('library.fines.waive_text')" @close="waiving = false">
            <AppField v-slot="{ id }" :label="t('library.fines.reason')" :error="reasonError">
                <input :id="id" v-model="reason" class="field-input" maxlength="255" />
            </AppField>
            <template #footer>
                <AppButton @click="waiving = false">{{ t('library.actions.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy === 'waive'" @click="waive">{{ t('library.fines.waive') }}</AppButton>
            </template>
        </AppDialog>
    </div>
</template>
