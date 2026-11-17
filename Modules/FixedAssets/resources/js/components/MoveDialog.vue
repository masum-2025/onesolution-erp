<script setup>
import { ref, watch } from 'vue';
import { MoveRight } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { fieldErrors } from '../lib';

/** Move an asset to another branch (under the one open now) and/or another room; kept in its history. */
const props = defineProps({ open: Boolean, asset: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const form = ref({ to_unit_id: '', to_location: '', moved_on: '', note: '' });
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    form.value = { to_unit_id: props.asset?.unit_id ?? '', to_location: props.asset?.location ?? '', moved_on: setup.today.value, note: '' };
});
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        await api.move(props.asset.id, { to_unit_id: form.value.to_unit_id || null, to_location: form.value.to_location.trim() || null, moved_on: form.value.moved_on || undefined, note: form.value.note.trim() || null });
        toast.success(t('fixed_assets.move.done'));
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
    <AppDialog :open="open" :icon="MoveRight" :title="t('fixed_assets.move.title', { tag: asset?.tag_no ?? '' })" :description="t('fixed_assets.move.text')" @close="emit('close')">
        <form id="fixed-asset-move" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.unit')" :error="err('to_unit_id')">
                <select :id="id" v-model="form.to_unit_id" class="field-input">
                    <option v-for="unit in setup.units.value" :key="unit.id" :value="unit.id">{{ '— '.repeat(Math.max(0, unit.depth - (setup.units.value[0]?.depth ?? 0))) }}{{ unit.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.location')" :error="err('to_location')" optional>
                <input :id="id" v-model="form.to_location" class="field-input" maxlength="100" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.moved_on')" :error="err('moved_on')">
                <DateInput :id="id" v-model="form.moved_on" not-future />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.note')" :error="err('note')" optional>
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset-move" variant="primary" :loading="saving">{{ t('fixed_assets.move.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
