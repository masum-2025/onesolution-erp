<script setup>
import { computed, ref, watch } from 'vue';
import { Truck } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, lineAmount, milliToText, money, qty, quantityToMilli } from '../lib';

/**
 * Goods sent out against a confirmed order: per line how much goes now
 * (what is still owed by default; less only when the company allows part
 * deliveries), the day and a note. Stock leaves the order's warehouse and a
 * draft invoice is made for the accountant. Carries an op_id, so a double
 * tap makes one delivery. Emits "saved" with the order.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    order: { type: Object, default: null },
    allowPartial: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'saved']);
const typed = ref({});
const day = ref('');
const note = ref('');
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

const lines = computed(() => (props.order?.lines ?? []).filter((line) => line.remaining_milli > 0));
watch(() => props.open, (open) => {
    if (!open) return;
    typed.value = Object.fromEntries(lines.value.map((line) => [line.id, milliToText(line.remaining_milli)]));
    day.value = localToday();
    note.value = '';
    errors.value = {};
    opId = newOpId();
});

// Zero is allowed (nothing of that item now); empty or not a number is not.
const milli = (line) => {
    const text = (typed.value[line.id] ?? '').trim();
    return text === '0' ? 0 : quantityToMilli(text);
};
const tooMuch = (line) => (milli(line) ?? 0) > line.remaining_milli;
const partial = computed(() => lines.value.some((line) => milli(line) !== line.remaining_milli));
const value = computed(() => lines.value.reduce((sum, line) => sum + lineAmount(milli(line) ?? 0, line.unit_price_minor), 0));
const ready = computed(() => day.value && lines.value.every((line) => milli(line) !== null && !tooMuch(line)) && value.value > 0 && (props.allowPartial || !partial.value));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.api.deliver(props.order.id, {
            base_version: props.order.version, op_id: opId, delivered_on: day.value, note: note.value.trim() || null,
            lines: lines.value.map((line) => ({ order_line_id: line.id, quantity_milli: milli(line) })),
        });
        toast.success(t('dealer_sales.deliver.done'));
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
    <AppDialog :open="open" :title="t('dealer_sales.deliver.title', { number: order?.number ?? '' })" :description="t('dealer_sales.deliver.text', { warehouse: order?.warehouse_name ?? '—' })" :icon="Truck" size="lg" @close="emit('close')">
        <form id="dealer-sales-deliver" class="space-y-4" novalidate @submit.prevent="save">
            <p v-if="!allowPartial" class="rounded-md bg-surface-2 px-3 py-2 text-[12.5px] text-muted">{{ t('dealer_sales.deliver.whole_only') }}</p>
            <p v-if="firstError(errors, 'lines', 'base_version')" class="text-[12.5px] text-bad">{{ firstError(errors, 'lines', 'base_version') }}</p>
            <ul class="space-y-2">
                <li v-for="(line, index) in lines" :key="line.id" class="flex flex-wrap items-center gap-2 rounded-md border border-line p-3">
                    <span class="min-w-0 flex-1 text-[13.5px]"><span class="block font-medium">{{ line.item_name }}</span>
                        <span class="text-[12px] text-muted">{{ t('dealer_sales.deliver.owed', { qty: qty(line.remaining_milli), ordered: qty(line.quantity_milli) }) }}</span></span>
                    <AppField v-slot="{ id }" :label="t('dealer_sales.deliver.now')" :error="tooMuch(line) ? t('dealer_sales.deliver.too_much') : firstError(errors, `lines.${index}.quantity_milli`)" class="w-32">
                        <input :id="id" v-model="typed[line.id]" class="field-input tabular" inputmode="decimal" dir="ltr" autocomplete="off" :readonly="!allowPartial" />
                    </AppField>
                </li>
            </ul>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.delivered_on')" :error="firstError(errors, 'delivered_on')">
                    <DateInput :id="id" v-model="day" />
                </AppField>
                <div class="self-end text-end text-[14px] font-semibold tabular-nums">{{ t('dealer_sales.deliver.value', { amount: money(value, order?.currency) }) }}</div>
                <AppField v-slot="{ id }" :label="t('dealer_sales.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                    <textarea :id="id" v-model="note" class="field-input" rows="2" maxlength="500" :placeholder="t('dealer_sales.deliver.note_hint')" />
                </AppField>
            </div>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-deliver" :icon="Truck" :loading="saving" :disabled="!ready">{{ t('dealer_sales.deliver.send') }}</AppButton>
        </template>
    </AppDialog>
</template>
