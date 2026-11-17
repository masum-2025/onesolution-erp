<script setup>
import { computed, ref, watch } from 'vue';
import { PackagePlus } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, MoneyInput, TranslatedFields, newOpId, toast, wholeNumber } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { bpToPercent, fieldErrors, nameOf, percentToBp } from '../lib';

/**
 * Register an asset or change one. How it loses value comes from its
 * category unless changed here. An old asset can bring the value it had
 * already lost and the month that covers. Once anything is in the books,
 * money facts are locked (the server says so) and only the rest changes.
 */
const props = defineProps({ open: Boolean, asset: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();

const blank = () => ({
    name: {}, category_id: '', unit_id: '', tag_no: '', serial_no: '', location: '', supplier: '', acquired_on: setup.today.value, warranty_until: '',
    cost_minor: null, residual_minor: null, paid_by: 'none', condition: 'good', note: '',
    own_terms: false, method: 'straight_line', life_months: '', rate_percent: '',
    is_old: false, opening_depreciation_minor: null, opening_to: '',
});
const form = ref(blank());
const errors = ref({});
const saving = ref(false);
const opId = ref('');

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId.value = newOpId();
    const asset = props.asset;
    form.value = asset ? {
        ...blank(), name: { ...asset.name }, category_id: asset.category?.id ?? '', unit_id: asset.unit_id, tag_no: asset.tag_no, serial_no: asset.serial_no ?? '',
        location: asset.location ?? '', supplier: asset.supplier ?? '', acquired_on: asset.acquired_on, warranty_until: asset.warranty_until ?? '',
        cost_minor: asset.cost_minor, residual_minor: asset.residual_minor, paid_by: asset.paid_by, condition: asset.condition, note: asset.note ?? '',
        method: asset.method, life_months: asset.life_months ? String(asset.life_months) : '', rate_percent: bpToPercent(asset.rate_bp),
    } : blank();
});

const category = computed(() => setup.categories.value.find((item) => item.id === form.value.category_id) ?? null);
watch(category, (picked) => {
    if (!picked || form.value.own_terms) return;
    form.value.method = picked.method;
    form.value.life_months = picked.life_months ? String(picked.life_months) : '';
    form.value.rate_percent = bpToPercent(picked.rate_bp);
});
const threshold = computed(() => setup.rules.value.capitalisation_threshold ?? 0);
const belowThreshold = computed(() => form.value.cost_minor !== null && form.value.cost_minor < threshold.value);
const err = (key) => errors.value[key]?.[0] ?? null;

function body() {
    const text = (value) => (String(value ?? '').trim() || null);
    const data = {
        name: form.value.name, category_id: form.value.category_id, tag_no: text(form.value.tag_no), serial_no: text(form.value.serial_no),
        location: text(form.value.location), supplier: text(form.value.supplier), acquired_on: form.value.acquired_on, warranty_until: form.value.warranty_until || null,
        cost_minor: form.value.cost_minor, paid_by: form.value.paid_by, condition: form.value.condition, note: text(form.value.note),
    };
    // A registered asset changes unit by a move (kept in its history), not here.
    if (form.value.unit_id && !props.asset) data.unit_id = form.value.unit_id;
    if (form.value.residual_minor !== null) data.residual_minor = form.value.residual_minor;
    if (form.value.own_terms) {
        data.method = form.value.method;
        if (form.value.method === 'straight_line') data.life_months = wholeNumber(form.value.life_months, { min: 1, max: 1200 });
        else data.rate_bp = percentToBp(form.value.rate_percent);
    }
    if (!props.asset && form.value.is_old) {
        data.opening_depreciation_minor = form.value.opening_depreciation_minor ?? 0;
        data.opening_to = form.value.opening_to;
    }
    if (props.asset) {
        // Unchanged money facts are not sent: an asset in the books keeps them.
        for (const key of ['cost_minor', 'paid_by', 'category_id', 'acquired_on']) if (data[key] === (key === 'category_id' ? props.asset.category?.id : props.asset[key])) delete data[key];
        if (data.residual_minor === props.asset.residual_minor) delete data.residual_minor;
        if (!data.tag_no || data.tag_no === props.asset.tag_no) delete data.tag_no;
    }
    return data;
}

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        if (props.asset) {
            await api.updateAsset(props.asset.id, { ...body(), base_version: props.asset.version });
            toast.success(t('fixed_assets.assets.saved'));
        } else {
            const made = await api.createAsset({ ...body(), op_id: opId.value });
            toast.success(t('fixed_assets.assets.added', { tag: made.data.tag_no }));
        }
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('fixed_assets.conflict'));
            emit('conflict');
        } else {
            errors.value = fieldErrors(error) ?? {};
            if (!fieldErrors(error)) toast.error(error.message);
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="PackagePlus" :title="asset ? t('fixed_assets.assets.edit_title', { tag: asset.tag_no }) : t('fixed_assets.assets.new')" :description="t('fixed_assets.assets.dialog_text')" @close="emit('close')">
        <form id="fixed-asset" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.name" :label="t('fixed_assets.fields.name')" required :maxlength="150" :errors="errors" error-prefix="name" autofocus />
            </div>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.category')" :error="err('category_id')">
                <select :id="id" v-model="form.category_id" class="field-input" required>
                    <option value="" disabled>{{ t('fixed_assets.fields.choose') }}</option>
                    <option v-for="item in setup.categories.value" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                </select>
            </AppField>
            <AppField v-if="!asset" v-slot="{ id }" :label="t('fixed_assets.fields.unit')" :hint="t('fixed_assets.fields.unit_hint')" :error="err('unit_id') ?? err('to_unit_id')" optional>
                <select :id="id" v-model="form.unit_id" class="field-input">
                    <option value="">{{ t('fixed_assets.fields.this_unit') }}</option>
                    <option v-for="unit in setup.units.value" :key="unit.id" :value="unit.id">{{ '— '.repeat(Math.max(0, unit.depth - (setup.units.value[0]?.depth ?? 0))) }}{{ unit.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.location')" :hint="t('fixed_assets.fields.location_hint')" :error="err('location')" optional>
                <input :id="id" v-model="form.location" class="field-input" maxlength="100" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.tag')" :hint="asset ? '' : t('fixed_assets.fields.tag_hint', { prefix: setup.rules.value.tag_prefix ?? '' })" :error="err('tag_no')" optional>
                <input :id="id" v-model="form.tag_no" class="field-input tabular" maxlength="30" autocapitalize="characters" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.serial')" :error="err('serial_no')" optional>
                <input :id="id" v-model="form.serial_no" class="field-input tabular" maxlength="80" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.supplier')" :error="err('supplier')" optional>
                <input :id="id" v-model="form.supplier" class="field-input" maxlength="150" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.acquired_on')" :error="err('acquired_on')">
                <DateInput :id="id" v-model="form.acquired_on" not-future required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.warranty_until')" :error="err('warranty_until')" optional>
                <DateInput :id="id" v-model="form.warranty_until" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.cost')" :hint="belowThreshold ? t('fixed_assets.assets.below_threshold', { amount: formatMoney({ amount: threshold, currency: setup.currency.value }) }) : ''" :error="err('cost_minor')">
                <MoneyInput :id="id" v-model="form.cost_minor" :currency="setup.currency.value" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.paid_by')" :hint="t('fixed_assets.fields.paid_by_hint')" :error="err('paid_by')">
                <select :id="id" v-model="form.paid_by" class="field-input">
                    <option v-for="way in ['none', 'cash', 'bank', 'payable']" :key="way" :value="way">{{ t(`fixed_assets.paid_by.${way}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.residual')" :hint="t('fixed_assets.fields.residual_hint')" :error="err('residual_minor')" optional>
                <MoneyInput :id="id" v-model="form.residual_minor" :currency="setup.currency.value" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.condition')" :error="err('condition')">
                <select :id="id" v-model="form.condition" class="field-input">
                    <option v-for="value in ['good', 'fair', 'poor']" :key="value" :value="value">{{ t(`fixed_assets.condition.${value}`) }}</option>
                </select>
            </AppField>

            <fieldset class="sm:col-span-2 space-y-3 rounded-xl border border-line p-3">
                <legend class="px-1 text-[13px] font-medium text-fg">{{ t('fixed_assets.assets.terms') }}</legend>
                <p v-if="category && !form.own_terms" class="text-[13px] text-fg-2">
                    {{ form.method === 'straight_line' ? t('fixed_assets.assets.terms_line', { months: form.life_months }) : t('fixed_assets.assets.terms_falling', { percent: form.rate_percent }) }}
                </p>
                <label class="inline-flex items-center gap-2 text-[13px]"><input v-model="form.own_terms" type="checkbox" class="size-4" />{{ t('fixed_assets.assets.own_terms') }}</label>
                <div v-if="form.own_terms" class="grid gap-3 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('fixed_assets.fields.method')" :error="err('method')">
                        <select :id="id" v-model="form.method" class="field-input">
                            <option v-for="method in ['straight_line', 'reducing_balance']" :key="method" :value="method">{{ t(`fixed_assets.method.${method}`) }}</option>
                        </select>
                    </AppField>
                    <AppField v-if="form.method === 'straight_line'" v-slot="{ id }" :label="t('fixed_assets.fields.life_months')" :error="err('life_months')">
                        <input :id="id" v-model="form.life_months" class="field-input tabular" inputmode="numeric" maxlength="4" />
                    </AppField>
                    <AppField v-else v-slot="{ id }" :label="t('fixed_assets.fields.rate')" :error="err('rate_bp')">
                        <input :id="id" v-model="form.rate_percent" class="field-input tabular" inputmode="decimal" maxlength="6" />
                    </AppField>
                </div>
            </fieldset>

            <fieldset v-if="!asset" class="sm:col-span-2 space-y-3 rounded-xl border border-line p-3">
                <legend class="px-1 text-[13px] font-medium text-fg">{{ t('fixed_assets.assets.old_title') }}</legend>
                <label class="inline-flex items-center gap-2 text-[13px]"><input v-model="form.is_old" type="checkbox" class="size-4" />{{ t('fixed_assets.assets.is_old') }}</label>
                <div v-if="form.is_old" class="grid gap-3 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('fixed_assets.fields.opening')" :error="err('opening_depreciation_minor')">
                        <MoneyInput :id="id" v-model="form.opening_depreciation_minor" :currency="setup.currency.value" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('fixed_assets.fields.opening_to')" :hint="t('fixed_assets.fields.opening_to_hint')" :error="err('opening_to')">
                        <input :id="id" v-model="form.opening_to" type="month" class="field-input" :max="setup.today.value.slice(0, 7)" />
                    </AppField>
                </div>
            </fieldset>

            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('fixed_assets.fields.note')" :error="err('note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset" variant="primary" :loading="saving">{{ t('fixed_assets.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
