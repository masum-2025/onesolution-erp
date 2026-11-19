<script setup>
import { computed, ref, watch } from 'vue';
import { RotateCcw } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../../api';
import { piecesOf, variantLabel } from '../../lib';

/**
 * Damaged pieces of a bundle cut again: how many (at most the bundle) and
 * why. They replace pieces; the order's cut count does not change. Used on
 * the order's bundles and on the scan page.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    orderId: { type: String, required: true },
    bundle: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const api = factoryApi(currentOrganization().id);
const quantity = ref('');
const reason = ref('');
const busy = ref(false);
let opId = '';
watch(() => props.open, (open) => {
    if (!open) return;
    quantity.value = '';
    reason.value = '';
    opId = newOpId();
});
const count = computed(() => piecesOf(quantity.value));
const tooMany = computed(() => count.value !== null && props.bundle && count.value > props.bundle.quantity);
const ready = computed(() => count.value > 0 && !tooMany.value && reason.value.trim().length >= 3);

async function save() {
    busy.value = true;
    try {
        const saved = await api.recut(props.orderId, props.bundle.id, { quantity: count.value, reason: reason.value.trim(), op_id: opId });
        toast.success(t('factory_erp.recut.saved', { pieces: formatNumber(saved.data.quantity), code: props.bundle.code }));
        emit('saved', saved.data);
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open && bundle !== null" :icon="RotateCcw" :title="t('factory_erp.recut.title', { code: bundle?.code ?? '' })"
        :description="t('factory_erp.recut.text', { variant: variantLabel(bundle?.variant_key ?? '') || '—', pieces: formatNumber(bundle?.quantity ?? 0) })" @close="emit('close')">
        <AppField v-slot="{ id }" :label="t('factory_erp.recut.quantity')" :error="tooMany ? t('factory_erp.recut.too_many', { most: formatNumber(bundle.quantity) }) : ''">
            <input :id="id" v-model="quantity" class="field-input tabular sm:w-40" inputmode="numeric" />
        </AppField>
        <AppField v-slot="{ id }" class="mt-3" :label="t('factory_erp.steps.reason')">
            <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('factory_erp.recut.reason_hint')" />
        </AppField>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('factory_erp.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.recut.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
