<script setup>
import { computed, ref, watch } from 'vue';
import { PackageX } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, MoneyInput, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { fieldErrors } from '../lib';

/**
 * Ask to sell, scrap, donate or write off an asset: the money received (and
 * where it went), the date and why. Shows the book value now and the gain or
 * loss it would make. Someone else approves it where the rule says so.
 */
const props = defineProps({ open: Boolean, asset: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const form = ref({});
const errors = ref({});
const saving = ref(false);
let opId = '';

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    form.value = { kind: 'sale', proceeds_minor: null, received_in: 'cash', disposed_on: setup.today.value, reason: '' };
});
const paid = computed(() => form.value.kind === 'sale');
const gain = computed(() => (props.asset ? (paid.value ? form.value.proceeds_minor ?? 0 : 0) - props.asset.book_value_minor : 0));
const money = (amount) => formatMoney({ amount: Math.abs(amount), currency: props.asset?.currency });
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    const proceeds = paid.value ? form.value.proceeds_minor ?? 0 : 0;
    try {
        const done = await api.dispose(props.asset.id, {
            kind: form.value.kind, proceeds_minor: proceeds, received_in: proceeds > 0 ? form.value.received_in : 'none',
            disposed_on: form.value.disposed_on || undefined, reason: form.value.reason.trim(), op_id: opId,
        });
        toast.success(t(done.data.status === 'approved' ? 'fixed_assets.dispose.done' : 'fixed_assets.dispose.asked'));
        emit('saved');
    } catch (error) {
        errors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="PackageX" tone="warn" :title="t('fixed_assets.dispose.title', { tag: asset?.tag_no ?? '' })" :description="t(setup.rules.value.disposal_needs_approval ? 'fixed_assets.dispose.text_approval' : 'fixed_assets.dispose.text_now')" @close="emit('close')">
        <form id="fixed-asset-dispose" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.disposal_kind')" :error="err('kind')">
                <select :id="id" v-model="form.kind" class="field-input">
                    <option v-for="kind in ['sale', 'scrap', 'donation', 'lost']" :key="kind" :value="kind">{{ t(`fixed_assets.disposal_kind.${kind}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.disposed_on')" :error="err('disposed_on')">
                <DateInput :id="id" v-model="form.disposed_on" :min="asset?.acquired_on" not-future />
            </AppField>
            <template v-if="paid">
                <AppField v-slot="{ id }" :label="t('fixed_assets.fields.proceeds')" :error="err('proceeds_minor')">
                    <MoneyInput :id="id" v-model="form.proceeds_minor" :currency="asset?.currency" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('fixed_assets.fields.received_in')" :error="err('received_in')">
                    <select :id="id" v-model="form.received_in" class="field-input">
                        <option v-for="way in ['cash', 'bank']" :key="way" :value="way">{{ t(`fixed_assets.paid_by.${way}`) }}</option>
                    </select>
                </AppField>
            </template>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('fixed_assets.fields.reason')" :error="err('reason')">
                <input :id="id" v-model="form.reason" class="field-input" minlength="3" maxlength="500" required />
            </AppField>
            <p v-if="asset" class="sm:col-span-2 rounded-lg bg-surface-2 p-3 text-[13px] text-fg-2">
                {{ t('fixed_assets.dispose.book_value', { amount: money(asset.book_value_minor) }) }}
                · <strong :class="gain < 0 ? 'text-bad' : 'text-ok'">{{ t(gain < 0 ? 'fixed_assets.dispose.loss' : 'fixed_assets.dispose.gain', { amount: money(gain) }) }}</strong>
            </p>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset-dispose" variant="danger" :loading="saving">{{ t(setup.rules.value.disposal_needs_approval ? 'fixed_assets.dispose.ask' : 'fixed_assets.dispose.now') }}</AppButton>
        </template>
    </AppDialog>
</template>
