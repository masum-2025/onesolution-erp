<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Wallet } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput, MoneyInput, TranslatedFields, localToday, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, money } from '../lib';

/**
 * A trade budget made or changed: its name, the territory and the category
 * (brand) it covers (none = all), its days and the amount. Schemes that
 * spend from it accrue what they cost on each delivery. An amount below
 * what is already spent is warned about here (the server keeps the rule).
 * A new budget carries an op_id, so sending twice makes it once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    budget: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const look = ref(null);
const form = reactive({ name: {}, territory_id: '', category_id: '', starts_on: '', ends_on: '', amount_minor: null, note: '' });
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

watch(() => props.open, async (open) => {
    if (!open) return;
    const row = props.budget;
    Object.assign(form, {
        name: { ...(row?.names ?? {}) }, territory_id: row?.territory_id ?? '', category_id: row?.category_id ?? '',
        starts_on: row?.starts_on ?? localToday(), ends_on: row?.ends_on ?? '', amount_minor: row?.amount_minor ?? null, note: row?.note ?? '',
    });
    errors.value = {};
    opId = newOpId();
    if (!look.value) {
        try {
            look.value = (await props.api.lookups()).data;
        } catch (error) {
            toast.error(error.message);
        }
    }
});
const currency = computed(() => props.budget?.currency ?? look.value?.currency ?? null);
const datesWrong = computed(() => form.ends_on && form.starts_on && form.ends_on < form.starts_on);
const belowSpent = computed(() => props.budget && form.amount_minor !== null && form.amount_minor < props.budget.spent_minor);
const ready = computed(() => form.name.en?.trim() && form.starts_on && form.ends_on && !datesWrong.value && form.amount_minor > 0);

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name, territory_id: form.territory_id || null, category_id: form.category_id || null,
        starts_on: form.starts_on, ends_on: form.ends_on, amount_minor: form.amount_minor, note: form.note.trim() || null,
    };
    try {
        const { data } = props.budget
            ? await props.api.updateBudget(props.budget.id, { ...body, base_version: props.budget.version })
            : await props.api.createBudget({ ...body, op_id: opId });
        toast.success(t('trade_schemes.common.saved'));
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
    <AppDialog :open="open" :title="t(budget ? 'trade_schemes.budget_form.edit_title' : 'trade_schemes.budget_form.new_title')" :description="t('trade_schemes.budget_form.text')" :icon="Wallet" @close="emit('close')">
        <form id="trade-schemes-budget" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.name" :label="t('trade_schemes.fields.name')" required :maxlength="120" :errors="errors" />
            </div>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.territory')" :error="firstError(errors, 'territory_id')" optional>
                <select :id="id" v-model="form.territory_id" class="field-input">
                    <option value="">{{ t('trade_schemes.budget_form.all_territories') }}</option>
                    <option v-for="row in look?.territories ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.category')" :error="firstError(errors, 'category_id')" optional>
                <select :id="id" v-model="form.category_id" class="field-input">
                    <option value="">{{ t('trade_schemes.budget_form.all_categories') }}</option>
                    <option v-for="row in look?.categories ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.starts_on')" :error="firstError(errors, 'starts_on')">
                <DateInput :id="id" v-model="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.ends_on')" :error="firstError(errors, 'ends_on') || (datesWrong ? t('trade_schemes.scheme_form.dates_wrong') : '')">
                <DateInput :id="id" v-model="form.ends_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.amount')" :error="firstError(errors, 'amount_minor')"
                      :hint="belowSpent ? t('trade_schemes.budget_form.below_spent', { spent: money(budget.spent_minor, currency) }) : ''" class="sm:col-span-2">
                <MoneyInput :id="id" v-model="form.amount_minor" :currency="currency" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('trade_schemes.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="trade-schemes-budget" :loading="saving" :disabled="!ready">{{ t('trade_schemes.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
