<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CalendarClock } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, CountInput, DateInput, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, milliToText, quantityToMilli } from '../lib';

/**
 * A plan made or changed: the order (from the orders still to plan; fixed
 * when changing), the line, pieces, not before which day, the learning curve,
 * minutes per piece (empty = the style's) and a note. The server works out
 * the start and end. Emits "saved" with the plan.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    look: { type: Object, default: null },
    orders: { type: Array, default: () => [] },
    plan: { type: Object, default: null },
    orderId: { type: String, default: '' },
    lineId: { type: String, default: '' },
    earliestOn: { type: String, default: '' },
});
const emit = defineEmits(['close', 'saved']);

const form = reactive({ order_id: '', line_id: '', quantity: 1, earliest_on: '', curve_id: '', smv: '', note: '' });
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

const editing = computed(() => !!props.plan);
const order = computed(() => props.orders.find((row) => row.id === form.order_id) ?? null);
const smvMilli = computed(() => (form.smv.trim() === '' ? null : quantityToMilli(form.smv, { aboveZero: true, wholeDigits: 5 })));

watch(() => props.open, (open) => {
    if (!open) return;
    const plan = props.plan;
    Object.assign(form, plan
        ? { order_id: plan.order_id, line_id: plan.line_id, quantity: plan.quantity, earliest_on: plan.earliest_on, curve_id: plan.curve_id ?? '', smv: milliToText(plan.smv_milli), note: plan.note ?? '' }
        : { order_id: props.orderId, line_id: props.lineId || (props.look?.lines?.[0]?.id ?? ''), quantity: 1, earliest_on: props.earliestOn || props.look?.today || '', curve_id: '', smv: '', note: '' });
    errors.value = {};
    opId = newOpId();
});
watch(() => form.order_id, () => {
    if (!editing.value && order.value) form.quantity = order.value.open;
});

async function save() {
    if (smvMilli.value === null && form.smv.trim() !== '') {
        errors.value = { smv_milli: [t('production_planning.plan.smv_invalid')] };
        return;
    }
    saving.value = true;
    errors.value = {};
    const body = {
        line_id: form.line_id, quantity: form.quantity, earliest_on: form.earliest_on, curve_id: form.curve_id || null,
        ...(smvMilli.value ? { smv_milli: smvMilli.value } : {}), note: form.note.trim() || null,
    };
    try {
        const { data } = editing.value
            ? await props.api.updatePlan(props.plan.id, { ...body, base_version: props.plan.version })
            : await props.api.createPlan({ ...body, order_id: form.order_id, op_id: opId });
        toast.success(t('production_planning.common.saved'));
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
    <AppDialog :open="open" :title="editing ? t('production_planning.plan.edit') : t('production_planning.plan.new')" :description="t('production_planning.plan.dialog_text')" :icon="CalendarClock" @close="emit('close')">
        <form id="production-planning-plan" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('production_planning.fields.order')" :error="firstError(errors, 'order_id')" class="sm:col-span-2">
                <select v-if="!editing" :id="id" v-model="form.order_id" class="field-input">
                    <option value="" disabled>{{ t('production_planning.plan.choose_order') }}</option>
                    <option v-for="row in orders" :key="row.id" :value="row.id">
                        {{ row.number }} · {{ row.style_code }} · {{ t('production_planning.plan.open_pieces', { count: row.open }) }}
                    </option>
                </select>
                <p v-else :id="id" class="text-[14px] font-medium">{{ plan.order_number }} · {{ plan.style_code }}</p>
                <p v-if="!editing && !orders.length" class="mt-1 text-[12.5px] text-muted">{{ t('production_planning.plan.no_orders') }}</p>
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.line')" :error="firstError(errors, 'line_id')">
                <select :id="id" v-model="form.line_id" class="field-input">
                    <option v-for="line in look?.lines ?? []" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.quantity')" :error="firstError(errors, 'quantity')" :hint="order ? t('production_planning.plan.open_pieces', { count: order.open }) : ''">
                <CountInput :id="id" v-model="form.quantity" :min="1" class="field-input tabular" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.earliest_on')" :error="firstError(errors, 'earliest_on')" :hint="t('production_planning.plan.earliest_hint')">
                <DateInput :id="id" v-model="form.earliest_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.curve')" :error="firstError(errors, 'curve_id')" optional>
                <select :id="id" v-model="form.curve_id" class="field-input">
                    <option value="">{{ t('production_planning.plan.full_speed') }}</option>
                    <option v-for="curve in look?.curves ?? []" :key="curve.id" :value="curve.id">{{ curve.name }} ({{ curve.steps.join(' → ') }}%)</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.smv')" :error="firstError(errors, 'smv_milli')" optional :hint="t('production_planning.plan.smv_hint')">
                <input :id="id" v-model="form.smv" class="field-input tabular" inputmode="decimal" dir="ltr" maxlength="10" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('production_planning.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('production_planning.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="production-planning-plan" :loading="saving" :disabled="!form.order_id || !form.line_id">{{ t('production_planning.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
