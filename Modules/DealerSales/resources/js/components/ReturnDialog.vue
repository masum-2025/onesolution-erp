<script setup>
import { computed, ref, watch } from 'vue';
import { PackageX } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { RETURN_KINDS, firstError, lineAmount, money, qty, quantityToMilli } from '../lib';

/**
 * A return or damage claim asked for against one delivery: what kind, why,
 * and per line how much (up to what was delivered less what was claimed
 * before, inside the return window). A return puts the goods back in stock;
 * a damage claim gives credit only. Someone else approves it; then a draft
 * credit note is made. Carries an op_id. Emits "saved" with the return.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    deliveryId: { type: String, default: null },
});
const emit = defineEmits(['close', 'saved']);
const delivery = ref(null);
const loading = ref(false);
const kind = ref('return');
const reason = ref('');
const typed = ref({});
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, async (open) => {
    if (!open || !props.deliveryId) return;
    errors.value = {};
    kind.value = 'return';
    reason.value = '';
    typed.value = {};
    delivery.value = null;
    opId = newOpId();
    loading.value = true;
    try {
        delivery.value = (await props.api.delivery(props.deliveryId)).data;
    } catch (error) {
        toast.error(error.message);
    } finally {
        loading.value = false;
    }
});

const kinds = computed(() => RETURN_KINDS.map((value) => ({ value, label: t(`dealer_sales.return_kinds.${value}`) })));
const lines = computed(() => delivery.value?.lines ?? []);
const milli = (line) => ((typed.value[line.id] ?? '').trim() === '' ? 0 : quantityToMilli(typed.value[line.id]));
const tooMuch = (line) => (milli(line) ?? 0) > line.returnable_milli;
const chosen = computed(() => lines.value.filter((line) => milli(line) > 0));
const value = computed(() => chosen.value.reduce((sum, line) => sum + lineAmount(milli(line), line.unit_price_minor), 0));
const ready = computed(() => reason.value.trim().length >= 3 && chosen.value.length && lines.value.every((line) => milli(line) !== null && !tooMuch(line)));

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await props.api.createReturn(props.deliveryId, {
            op_id: opId, kind: kind.value, reason: reason.value.trim(),
            lines: chosen.value.map((line) => ({ delivery_line_id: line.id, quantity_milli: milli(line) })),
        });
        toast.success(t('dealer_sales.return.sent'));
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
    <AppDialog :open="open" :title="t('dealer_sales.return.title', { number: delivery?.number ?? '' })" :description="t('dealer_sales.return.text')" :icon="PackageX" size="lg" @close="emit('close')">
        <p v-if="loading" class="text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
        <form v-else-if="delivery" id="dealer-sales-return" class="space-y-4" novalidate @submit.prevent="save">
            <fieldset>
                <legend class="mb-1.5 text-[13px] font-medium">{{ t('dealer_sales.fields.return_kind') }}</legend>
                <AppSegmented v-model="kind" :options="kinds" :label="t('dealer_sales.fields.return_kind')" />
                <p class="mt-1.5 text-[12.5px] text-muted">{{ t(`dealer_sales.return.${kind}_hint`) }}</p>
            </fieldset>
            <p v-if="firstError(errors, 'lines', 'delivery')" class="text-[12.5px] text-bad">{{ firstError(errors, 'lines', 'delivery') }}</p>
            <ul class="space-y-2">
                <li v-for="(line, index) in lines" :key="line.id" class="flex flex-wrap items-center gap-2 rounded-md border border-line p-3" :class="line.returnable_milli ? '' : 'opacity-60'">
                    <span class="min-w-0 flex-1 text-[13.5px]"><span class="block font-medium">{{ line.item_name }}</span>
                        <span class="text-[12px] text-muted">{{ t('dealer_sales.return.can_return', { qty: qty(line.returnable_milli), delivered: qty(line.quantity_milli) }) }}</span></span>
                    <AppField v-slot="{ id }" :label="t('dealer_sales.fields.quantity')" :error="tooMuch(line) ? t('dealer_sales.return.too_much') : firstError(errors, `lines.${index}.quantity_milli`)" class="w-32">
                        <input :id="id" v-model="typed[line.id]" class="field-input tabular" inputmode="decimal" dir="ltr" autocomplete="off" :disabled="!line.returnable_milli" placeholder="0" />
                    </AppField>
                </li>
            </ul>
            <p class="text-end text-[14px] font-semibold tabular-nums">{{ t('dealer_sales.return.value', { amount: money(value, delivery.currency) }) }}</p>
            <AppField v-slot="{ id }" :label="t('dealer_sales.fields.reason')" :error="firstError(errors, 'reason')" :hint="t('dealer_sales.return.reason_hint')">
                <textarea :id="id" v-model="reason" class="field-input" rows="2" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_sales.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-sales-return" :loading="saving" :disabled="!ready">{{ t('dealer_sales.return.send') }}</AppButton>
        </template>
    </AppDialog>
</template>
