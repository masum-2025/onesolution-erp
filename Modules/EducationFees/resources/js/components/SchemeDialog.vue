<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { GraduationCap } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { parsePercent, percentText } from '../lib';

/**
 * A scholarship scheme added or changed. "Discount": the institution bears
 * it (each chosen student gets a discount). "Fund": a donor's money pays
 * each bill's share. Who pays is fixed once saved; the rest can change.
 */
const props = defineProps({ open: Boolean, scheme: { type: Object, default: null }, donors: { type: Array, default: () => [] } });
const emit = defineEmits(['close', 'saved']);
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const form = reactive({ name: '', pays_as: 'discount', donor_id: '', mode: 'percent', percent: '', amount_minor: null, amount_bad: false, head_id: '', seats: '', criteria: '', starts_on: '', ends_on: '' });
const errors = ref({});
const saving = ref(false);
watch(() => props.open, (open) => {
    if (!open) return;
    const s = props.scheme ?? {};
    Object.assign(form, {
        name: s.name ?? '', pays_as: s.pays_as ?? 'discount', donor_id: s.donor_id ?? '', mode: s.mode ?? 'percent', percent: s.percent_bp ? percentText(s.percent_bp) : '',
        amount_minor: s.amount_minor ?? null, amount_bad: false, head_id: s.head_id ?? '', seats: s.seats ? String(s.seats) : '', criteria: s.criteria ?? '',
        starts_on: s.starts_on ?? setup.today.value, ends_on: s.ends_on ?? '',
    });
    errors.value = {};
});
const heads = computed(() => (setup.data.value?.heads ?? []).filter((head) => head.is_active || head.id === form.head_id));
const activeDonors = computed(() => props.donors.filter((donor) => donor.status === 'active'));
const percentBp = computed(() => parsePercent(form.percent));
const seats = computed(() => (form.seats.trim() === '' ? null : /^\d+$/.test(form.seats.trim()) && Number(form.seats) > 0 ? Number(form.seats) : NaN));
const ready = computed(() => form.name.trim().length >= 2 && form.starts_on && !Number.isNaN(seats.value)
    && (form.pays_as === 'discount' || form.donor_id)
    && (form.mode === 'percent' ? percentBp.value : !form.amount_bad && form.amount_minor > 0));

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name.trim(), mode: form.mode, head_id: form.head_id || null, seats: seats.value, criteria: form.criteria.trim() || null,
        starts_on: form.starts_on, ends_on: form.ends_on || null,
        ...(form.mode === 'percent' ? { percent_bp: percentBp.value } : { amount_minor: form.amount_minor }),
    };
    try {
        const { data } = props.scheme
            ? await api.updateScholarship(props.scheme.id, { ...body, base_version: props.scheme.version })
            : await api.createScholarship({ ...body, pays_as: form.pays_as, donor_id: form.pays_as === 'fund' ? form.donor_id : null });
        toast.success(t('education_fees.scholarships.saved'));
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
    <AppDialog :open="open" :title="t(scheme ? 'education_fees.scholarships.edit_title' : 'education_fees.scholarships.add_title')" :description="t('education_fees.scholarships.dialog_text')" :icon="GraduationCap" @close="emit('close')">
        <form id="fee-scheme" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.name')" class="sm:col-span-2" :error="errors.name?.[0] ?? null">
                <input :id="id" v-model="form.name" class="field-input" maxlength="160" :placeholder="t('education_fees.scholarships.name_hint')" />
            </AppField>
            <AppField :label="t('education_fees.scholarships.pays_as')" class="sm:col-span-2" :hint="t(`education_fees.scholarships.pays_as_help.${form.pays_as}`)">
                <p v-if="scheme" class="text-[13.5px] font-medium text-fg">{{ t(`education_fees.scholarships.pays_as_kinds.${form.pays_as}`) }}</p>
                <AppSegmented v-else v-model="form.pays_as" :label="t('education_fees.scholarships.pays_as')" :options="['discount', 'fund'].map((value) => ({ value, label: t(`education_fees.scholarships.pays_as_kinds.${value}`) }))" />
            </AppField>
            <AppField v-if="form.pays_as === 'fund'" v-slot="{ id }" :label="t('education_fees.scholarships.donor')" class="sm:col-span-2"
                :error="errors.donor_id?.[0] ?? (!scheme && !activeDonors.length ? t('education_fees.scholarships.no_donors') : null)">
                <select :id="id" v-model="form.donor_id" class="field-input" :disabled="!!scheme">
                    <option value="" disabled>{{ t('education_fees.scholarships.choose_donor') }}</option>
                    <option v-for="donor in (scheme ? donors : activeDonors)" :key="donor.id" :value="donor.id">{{ donor.name }}</option>
                </select>
            </AppField>
            <AppField :label="t('education_fees.discount.mode')" class="sm:col-span-2">
                <AppSegmented v-model="form.mode" :label="t('education_fees.discount.mode')" :options="[{ value: 'percent', label: t('education_fees.discount.percent') }, { value: 'fixed', label: t('education_fees.scholarships.fixed_per_bill') }]" />
            </AppField>
            <AppField v-if="form.mode === 'percent'" v-slot="{ id }" :label="t('education_fees.discount.percent_label')"
                :error="(form.percent && !percentBp ? t('education_fees.discount.percent_invalid') : null) ?? errors.percent_bp?.[0] ?? null">
                <input :id="id" v-model="form.percent" inputmode="decimal" class="field-input" placeholder="50" />
            </AppField>
            <AppField v-else v-slot="{ id }" :label="t('education_fees.scholarships.amount_per_bill')"
                :error="(form.amount_bad ? t('education_fees.counter.amount_invalid') : null) ?? errors.amount_minor?.[0] ?? null">
                <MoneyInput :id="id" v-model="form.amount_minor" v-model:invalid="form.amount_bad" :currency="setup.currency.value" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.discount.head')" :error="errors.head_id?.[0] ?? null">
                <select :id="id" v-model="form.head_id" class="field-input">
                    <option value="">{{ t('education_fees.discount.all_heads') }}</option>
                    <option v-for="head in heads" :key="head.id" :value="head.id">{{ head.code }} · {{ textIn(head.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.seats')" :hint="t('education_fees.scholarships.seats_help')"
                :error="(Number.isNaN(seats) ? t('education_fees.scholarships.seats_invalid') : null) ?? errors.seats?.[0] ?? null">
                <input :id="id" v-model="form.seats" inputmode="numeric" class="field-input sm:w-32" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.discount.starts_on')" :error="errors.starts_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.discount.ends_on')" :error="errors.ends_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.ends_on" :min="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.criteria')" class="sm:col-span-2" :hint="t('education_fees.scholarships.criteria_help')" :error="errors.criteria?.[0] ?? null">
                <textarea :id="id" v-model="form.criteria" rows="2" class="field-input" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="fee-scheme" :loading="saving" :disabled="!ready">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
