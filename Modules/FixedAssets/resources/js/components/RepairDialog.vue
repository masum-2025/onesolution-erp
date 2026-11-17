<script setup>
import { ref, watch } from 'vue';
import { Wrench } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, DateInput, MoneyInput, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { fieldErrors } from '../lib';

/** Write down a service, repair or inspection, its cost and when the next is due; "under repair" while it is away. */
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
    form.value = { kind: 'repair', description: '', vendor: '', cost_minor: null, done_on: setup.today.value, next_due_on: '', under_repair: props.asset?.status === 'under_repair' };
});
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        await api.maintain(props.asset.id, {
            kind: form.value.kind, description: form.value.description.trim(), vendor: form.value.vendor.trim() || null, cost_minor: form.value.cost_minor ?? 0,
            done_on: form.value.done_on || undefined, next_due_on: form.value.next_due_on || null, under_repair: form.value.under_repair, op_id: opId,
        });
        toast.success(t('fixed_assets.repair.done'));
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
    <AppDialog :open="open" :icon="Wrench" :title="t('fixed_assets.repair.title', { tag: asset?.tag_no ?? '' })" :description="t('fixed_assets.repair.text')" @close="emit('close')">
        <form id="fixed-asset-repair" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.kind')" :error="err('kind')">
                <select :id="id" v-model="form.kind" class="field-input">
                    <option v-for="kind in ['repair', 'service', 'inspection']" :key="kind" :value="kind">{{ t(`fixed_assets.repair_kind.${kind}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.done_on')" :error="err('done_on')">
                <DateInput :id="id" v-model="form.done_on" not-future />
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('fixed_assets.fields.description')" :error="err('description')">
                <input :id="id" v-model="form.description" class="field-input" maxlength="500" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.vendor')" :error="err('vendor')" optional>
                <input :id="id" v-model="form.vendor" class="field-input" maxlength="150" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.repair_cost')" :error="err('cost_minor')" optional>
                <MoneyInput :id="id" v-model="form.cost_minor" :currency="setup.currency.value" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.next_due_on')" :error="err('next_due_on')" optional>
                <DateInput :id="id" v-model="form.next_due_on" not-past />
            </AppField>
            <div class="flex items-end">
                <AppSwitch v-model="form.under_repair" show-label :label="t('fixed_assets.repair.away')" />
            </div>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset-repair" variant="primary" :loading="saving">{{ t('fixed_assets.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
