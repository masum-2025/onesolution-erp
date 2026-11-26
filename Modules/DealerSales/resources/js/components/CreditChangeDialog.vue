<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { ShieldCheck } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, CountInput, MoneyInput, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, money } from '../lib';

/**
 * A credit change for one dealer: new terms (limit and / or credit days),
 * putting the dealer on hold, or lifting a hold; always with a reason.
 * Raising the limit or days and lifting a hold wait for someone else to
 * approve; lowering and holding take effect at once (the server decides).
 * Carries an op_id, so sending twice on a slow network asks once.
 */
const props = defineProps({
    open: Boolean,
    kind: { type: String, default: 'terms' },
    api: { type: Object, required: true },
    dealer: { type: Object, default: null },
    credit: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const form = reactive({ new_limit_minor: null, new_credit_days: null, reason: '' });
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { new_limit_minor: props.credit?.limit_minor ?? null, new_credit_days: props.credit?.credit_days ?? null, reason: '' });
    errors.value = {};
    opId = newOpId();
});

const terms = computed(() => props.kind === 'terms');
const limitChanged = computed(() => form.new_limit_minor !== null && form.new_limit_minor !== props.credit?.limit_minor);
const daysChanged = computed(() => form.new_credit_days !== null && form.new_credit_days !== props.credit?.credit_days);
const needsApproval = computed(() => props.kind === 'release'
    || (terms.value && ((limitChanged.value && form.new_limit_minor > (props.credit?.limit_minor ?? 0)) || (daysChanged.value && form.new_credit_days > (props.credit?.credit_days ?? 0)))));
const ready = computed(() => form.reason.trim().length >= 3 && (!terms.value || limitChanged.value || daysChanged.value));

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        kind: props.kind, reason: form.reason.trim(), op_id: opId,
        ...(terms.value && limitChanged.value ? { new_limit_minor: form.new_limit_minor } : {}),
        ...(terms.value && daysChanged.value ? { new_credit_days: form.new_credit_days } : {}),
    };
    try {
        const { data } = await props.api.requestCredit(props.dealer.id, body);
        toast.success(t(data.request.status === 'pending' ? 'dealer_sales.credit.sent_for_approval' : 'dealer_sales.credit.changed'));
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
    <AppDialog :open="open" :title="t(`dealer_sales.credit.${kind}_title`, { name: dealer?.name ?? '' })" :description="t(`dealer_sales.credit.${kind}_text`)" :icon="ShieldCheck" @close="emit('close')">
        <form id="dealer-sales-credit-change" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <template v-if="terms">
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.credit_limit')" :error="firstError(errors, 'new_limit_minor')" :hint="t('dealer_sales.credit.now', { value: money(credit?.limit_minor, credit?.currency) })">
                    <MoneyInput :id="id" v-model="form.new_limit_minor" :currency="credit?.currency" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.credit_days')" :error="firstError(errors, 'new_credit_days')" :hint="t('dealer_sales.credit.now', { value: credit?.credit_days ?? '—' })">
                    <CountInput :id="id" v-model="form.new_credit_days" :min="0" :max="365" />
                </AppField>
            </template>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.reason')" :error="firstError(errors, 'reason', 'kind')" :hint="t('dealer_sales.credit.reason_hint')" class="sm:col-span-2">
                <textarea :id="id" v-model="form.reason" class="field-input" rows="2" maxlength="300" />
            </AppField>
            <p class="rounded-md px-3 py-2 text-[13px] sm:col-span-2" :class="needsApproval ? 'bg-warn-soft' : 'bg-surface-2'">{{ t(needsApproval ? 'dealer_sales.credit.will_wait' : 'dealer_sales.credit.at_once') }}</p>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-credit-change" :loading="saving" :disabled="!ready">{{ t(needsApproval ? 'dealer_sales.credit.send' : 'dealer_sales.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
