<script setup>
import { ref, watch } from 'vue';
import { Tags } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, TranslatedFields, toast, wholeNumber } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { bpToPercent, fieldErrors, percentToBp } from '../lib';

/** Add or change a kind of asset: how it loses value and which account its cost goes to. Assets already registered keep their own terms. */
const props = defineProps({ open: Boolean, category: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = assetsApi(currentOrganization().id);
const COST_KEYS = ['fixed_assets.furniture', 'fixed_assets.equipment', 'fixed_assets.vehicles', 'fixed_assets.buildings'];
const form = ref({});
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    const item = props.category;
    form.value = {
        code: item?.code ?? '', name: { ...(item?.name ?? {}) }, method: item?.method ?? 'straight_line', life_months: item?.life_months ? String(item.life_months) : '',
        rate_percent: bpToPercent(item?.rate_bp), residual_percent: item ? String(item.residual_bp / 100) : '0', cost_key: item?.cost_key ?? COST_KEYS[1], is_active: item?.is_active ?? true,
    };
});
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        code: form.value.code.trim(), name: form.value.name, method: form.value.method, cost_key: form.value.cost_key,
        life_months: form.value.method === 'straight_line' ? wholeNumber(form.value.life_months, { min: 1, max: 1200 }) : null,
        rate_bp: form.value.method === 'reducing_balance' ? percentToBp(form.value.rate_percent) : null,
        residual_bp: percentToBp(form.value.residual_percent) ?? 0,
    };
    try {
        if (props.category) await api.updateCategory(props.category.id, { ...body, is_active: form.value.is_active, base_version: props.category.version });
        else await api.createCategory(body);
        toast.success(t('fixed_assets.categories.saved'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('fixed_assets.conflict'));
            emit('conflict');
            return;
        }
        errors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="Tags" :title="category ? t('fixed_assets.categories.edit') : t('fixed_assets.categories.new')" :description="t('fixed_assets.categories.dialog_text')" @close="emit('close')">
        <form id="fixed-asset-category" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.name" :label="t('fixed_assets.fields.name')" required :maxlength="100" :errors="errors" error-prefix="name" autofocus />
            </div>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.code')" :hint="t('fixed_assets.fields.code_hint')" :error="err('code')">
                <input :id="id" v-model="form.code" class="field-input tabular" maxlength="20" autocapitalize="characters" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.cost_key')" :hint="t('fixed_assets.fields.cost_key_hint')" :error="err('cost_key')">
                <select :id="id" v-model="form.cost_key" class="field-input">
                    <option v-for="key in COST_KEYS" :key="key" :value="key">{{ t(`fixed_assets.cost_key.${key.split('.')[1]}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.method')" :error="err('method')">
                <select :id="id" v-model="form.method" class="field-input">
                    <option v-for="method in ['straight_line', 'reducing_balance']" :key="method" :value="method">{{ t(`fixed_assets.method.${method}`) }}</option>
                </select>
            </AppField>
            <AppField v-if="form.method === 'straight_line'" v-slot="{ id }" :label="t('fixed_assets.fields.life_months')" :hint="t('fixed_assets.fields.life_hint')" :error="err('life_months')">
                <input :id="id" v-model="form.life_months" class="field-input tabular" inputmode="numeric" maxlength="4" required />
            </AppField>
            <AppField v-else v-slot="{ id }" :label="t('fixed_assets.fields.rate')" :error="err('rate_bp')">
                <input :id="id" v-model="form.rate_percent" class="field-input tabular" inputmode="decimal" maxlength="6" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.residual_percent')" :hint="t('fixed_assets.fields.residual_percent_hint')" :error="err('residual_bp')">
                <input :id="id" v-model="form.residual_percent" class="field-input tabular" inputmode="decimal" maxlength="6" />
            </AppField>
            <div v-if="category" class="flex items-end">
                <AppSwitch v-model="form.is_active" show-label :label="t('fixed_assets.categories.active')" />
            </div>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset-category" variant="primary" :loading="saving">{{ t('fixed_assets.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
