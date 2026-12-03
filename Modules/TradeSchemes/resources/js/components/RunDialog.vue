<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Calculator } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, newOpId, toast } from '@/ui';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { firstError } from '../lib';

/**
 * A commission run worked out for a finished period of a plan: a target's
 * plan takes the target's days; any other plan asks for days inside its
 * own. The server works out each dealer's line (it refuses a period not yet
 * over). The run carries an op_id, so sending twice makes it once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    plan: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const form = reactive({ period_from: '', period_to: '' });
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, (open) => {
    if (!open) return;
    Object.assign(form, { period_from: props.plan?.starts_on ?? '', period_to: props.plan?.ends_on ?? '' });
    errors.value = {};
    opId = newOpId();
});
const byTarget = computed(() => !!props.plan?.target_id);
const datesWrong = computed(() => form.period_from && form.period_to && form.period_to < form.period_from);
const ready = computed(() => byTarget.value || (form.period_from && form.period_to && !datesWrong.value));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.api.createRun({ plan_id: props.plan.id, op_id: opId, ...(byTarget.value ? {} : { period_from: form.period_from, period_to: form.period_to }) });
        toast.success(t('trade_schemes.run_form.done'));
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
    <AppDialog :open="open" :title="t('trade_schemes.run_form.title', { name: plan?.name ?? '' })" :description="t('trade_schemes.run_form.text')" :icon="Calculator" @close="emit('close')">
        <form id="trade-schemes-run" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <p v-if="byTarget" class="rounded-md bg-surface-2 px-3 py-2 text-[13px] sm:col-span-2">
                {{ t('trade_schemes.run_form.target_days', { target: plan.target_number, from: formatDate(plan.starts_on), to: formatDate(plan.ends_on) }) }}
            </p>
            <template v-else>
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.period_from')" :error="firstError(errors, 'period_from')">
                    <DateInput :id="id" v-model="form.period_from" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.period_to')" :error="firstError(errors, 'period_to') || (datesWrong ? t('trade_schemes.scheme_form.dates_wrong') : '')">
                    <DateInput :id="id" v-model="form.period_to" />
                </AppField>
            </template>
            <p v-if="byTarget && firstError(errors, 'period_from', 'plan_id')" class="text-[13px] text-bad sm:col-span-2">{{ firstError(errors, 'period_from', 'plan_id') }}</p>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('trade_schemes.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="trade-schemes-run" :loading="saving" :disabled="!ready">{{ t('trade_schemes.run_form.submit') }}</AppButton>
        </template>
    </AppDialog>
</template>
