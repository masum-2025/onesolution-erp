<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ArrowLeft, ArrowRight, Check, Plus, RotateCcw, UserPlus } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import SourceBadge from '@/components/SourceBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { hrmApi } from '../api';
import { addDays, departmentsOf, hirePayload, missingCustom, missingRequired, placeOf, today } from '../lib';
import CustomFieldInputs from '../components/CustomFieldInputs.vue';
import UnitPicker from '../components/UnitPicker.vue';

/**
 * Hiring in three steps: the person, the job, a last check. Which details
 * are required and which kinds of employment exist come from the chosen
 * unit's rules (reloaded when the unit changes); the server checks again.
 */
const org = currentOrganization();
const hrm = hrmApi(org.id);
const router = useRouter();

const PERSON = ['full_name', 'full_name_local', 'date_of_birth', 'gender', 'phone', 'email', 'national_id', 'tax_id', 'address', 'emergency_contact'];
const stepKeys = ['person', 'job', 'review'];
const step = ref(0);
const saving = ref(false);
const errors = ref({});

const form = reactive({
    full_name: '',
    full_name_local: '',
    date_of_birth: '',
    gender: '',
    phone: '',
    email: '',
    national_id: '',
    tax_id: '',
    address: { line1: '', line2: '', city: '', district: '', postcode: '' },
    emergency_contact: { name: '', relation: '', phone: '' },
    organization_id: org.id,
    position_id: '',
    employment_type: '',
    manager_id: '',
    joined_on: today(),
    employee_code: '',
    custom: {},
});

const options = useResource(() => hrm.formOptions(form.organization_id));
const units = useResource(() => api('/api/organizations', { query: { per_page: 100 } }));
const positions = useResource(() => hrm.positions());
const managers = useResource(() => hrm.employees({ per_page: 100 }));

watch(() => form.organization_id, () => options.reload());

// The employee code: the next one of the company's format, shown before saving.
// Left as shown, the server gives the next free code when saving; typed over, that code is used.
const nextCode = useResource(() => hrm.nextCode(form.organization_id, form.joined_on));
const suggested = computed(() => nextCode.data.value?.data.code ?? '');
const manualCode = computed(() => nextCode.data.value?.data.manual ?? false);
const codeTyped = ref(false);
watch(() => [form.organization_id, form.joined_on], () => nextCode.reload());
watch(suggested, (code) => {
    if (!codeTyped.value) form.employee_code = code;
});
function typeCode(value) {
    form.employee_code = value;
    codeTyped.value = value.trim() !== '' && value.trim() !== suggested.value;
}
function resetCode() {
    codeTyped.value = false;
    form.employee_code = suggested.value;
}
watch(options.data, (value) => {
    const types = value?.data.employment_types ?? [];
    if (!types.some((type) => type.value === form.employment_type)) form.employment_type = types[0]?.value ?? '';
});

const opts = computed(() => options.data.value?.data ?? null);
const required = computed(() => new Set(opts.value?.required_fields ?? []));
// Extra fields of the chosen unit (its own and those set up above it).
const customFields = computed(() => opts.value?.custom_fields ?? []);
const allUnits = computed(() => units.data.value?.data ?? []);
const unitName = (id) => allUnits.value.find((unit) => unit.id === id)?.display_name ?? opts.value?.unit.name ?? '';
// A sub-department by its path: "Production › Cutting".
const departmentName = (id) => departmentsOf(allUnits.value, placeOf(allUnits.value, id)).find((unit) => unit.id === id)?.label ?? unitName(id);

// A designation added on the spot, chosen at once.
const newPosition = reactive({ open: false, en: '', bn: '', saving: false, error: null });
async function addPosition() {
    newPosition.saving = true;
    newPosition.error = null;
    try {
        const { data } = await hrm.createPosition({ title: { en: newPosition.en.trim(), ...(newPosition.bn.trim() ? { bn: newPosition.bn.trim() } : {}) } });
        await positions.reload();
        form.position_id = data.id;
        Object.assign(newPosition, { open: false, en: '', bn: '' });
        toast.success(t('hrm.positions.saved'));
    } catch (error) {
        newPosition.error = Object.values(error.errors ?? {})[0]?.[0] ?? error.message;
    } finally {
        newPosition.saving = false;
    }
}
const activeManagers = computed(() => (managers.data.value?.data ?? []).filter((person) => person.status !== 'exited'));
const probationEnds = computed(() => {
    const days = opts.value?.probation_days.value ?? 0;
    return days > 0 ? addDays(form.joined_on, days) : null;
});

function label(field) {
    if (field === 'national_id' && opts.value) return opts.value.national_id.label;
    if (field.startsWith('custom.')) return customFields.value.find((item) => `custom.${item.key}` === field)?.label ?? field;
    return t(`hrm.fields.${field === 'organization_id' ? 'unit' : field}`);
}

/** What is still missing on this step (rules first, then the always-required ones). */
function missingOn(index) {
    if (index === 0) return [...new Set([...(form.full_name.trim() ? [] : ['full_name']), ...missingRequired(form, [...required.value].filter((field) => PERSON.includes(field)))])];
    if (index === 1) return [...['employment_type', 'joined_on', 'organization_id'].filter((field) => !form[field]), ...missingCustom(customFields.value, form.custom).map((field) => `custom.${field.key}`)];
    return [];
}

const blocking = computed(() => missingOn(step.value));

function next() {
    if (blocking.value.length) return;
    step.value += 1;
}

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const body = hirePayload(form);
        if (body.organization_id === org.id) delete body.organization_id;
        // Only a code typed in by hand is sent; otherwise the server gives the next one.
        if (!codeTyped.value || !manualCode.value) delete body.employee_code;
        // Only the fields of the unit chosen last (another unit may ask other things).
        if (body.custom) body.custom = Object.fromEntries(Object.entries(body.custom).filter(([key]) => customFields.value.some((field) => field.key === key)));
        const { data } = await hrm.hire(body);
        toast.success(t('hrm.hire_page.saved', { name: data.full_name, code: data.employee_code }));
        router.push({ name: 'hrm-employee', params: { id: data.id } });
    } catch (error) {
        errors.value = error.errors ?? {};
        // Back to the step that holds the first field with a problem.
        const first = Object.keys(errors.value)[0]?.split('.')[0];
        if (first) step.value = PERSON.includes(first) ? 0 : 1;
        if (!first) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

function fieldError(name) {
    return errors.value[name]?.[0] ?? errors.value[`${name}.line1`]?.[0] ?? null;
}
</script>

<template>
    <PageFrame guide="hrm.guide.hire" :guide-settings="{ name: 'module-settings', params: { module: 'hrm' } }" :title="t('hrm.hire_page.title')" :description="t('hrm.hire_page.text')" width="md">
        <template #actions>
            <AppButton variant="ghost" :to="{ name: 'hrm' }" :icon="ArrowLeft">{{ t('hrm.profile.back') }}</AppButton>
        </template>

        <ol class="mb-5 grid grid-cols-3 gap-2" :aria-label="t('hrm.hire_page.title')">
            <li v-for="(key, index) in stepKeys" :key="key" class="flex items-center gap-2 rounded-xl px-3 py-2 text-[12.5px]" :class="index === step ? 'bg-brand-soft font-medium text-brand-text' : 'bg-subtle text-muted'" :aria-current="index === step ? 'step' : undefined">
                <span class="grid size-5 place-items-center rounded-full text-[11px]" :class="index < step ? 'bg-ok text-white' : 'bg-surface'">
                    <Check v-if="index < step" class="size-3" aria-hidden="true" />
                    <template v-else>{{ index + 1 }}</template>
                </span>
                <span class="truncate">{{ t(`hrm.hire_page.steps.${key}`) }}</span>
            </li>
        </ol>

        <section class="card p-5 sm:p-6">
            <SkeletonRows v-if="options.loading.value && !opts" :rows="5" />
            <ErrorState v-else-if="options.error.value" compact :error="options.error.value" @retry="options.reload()" />

            <form v-else class="space-y-5" novalidate @submit.prevent="step < 2 ? next() : save()">
                <!-- 1. The person -->
                <div v-show="step === 0" class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('hrm.fields.full_name')" :error="fieldError('full_name')" class="sm:col-span-2">
                        <input :id="id" v-model="form.full_name" class="field-input" autocomplete="name" maxlength="150" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.full_name_local')" :error="fieldError('full_name_local')" optional class="sm:col-span-2">
                        <input :id="id" v-model="form.full_name_local" class="field-input" lang="bn" maxlength="150" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.phone')" :hint="t('core.words.phone_hint')" :error="fieldError('phone')" :optional="!required.has('phone')">
                        <input :id="id" v-model="form.phone" type="tel" class="field-input" dir="ltr" autocomplete="tel" maxlength="30" placeholder="01XXXXXXXXX" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.email')" :error="fieldError('email')" :optional="!required.has('email')">
                        <input :id="id" v-model="form.email" type="email" class="field-input" dir="ltr" autocomplete="email" maxlength="190" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.date_of_birth')" :error="fieldError('date_of_birth')" :optional="!required.has('date_of_birth')">
                        <DateInput :id="id" v-model="form.date_of_birth" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.gender')" :error="fieldError('gender')" :optional="!required.has('gender')">
                        <select :id="id" v-model="form.gender" class="field-input">
                            <option value="">–</option>
                            <option v-for="gender in opts?.genders ?? []" :key="gender.value" :value="gender.value">{{ gender.label }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="label('national_id')" :error="fieldError('national_id')" :optional="!required.has('national_id')">
                        <input :id="id" v-model="form.national_id" class="field-input" dir="ltr" autocomplete="off" maxlength="40" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.tax_id')" :error="fieldError('tax_id')" optional>
                        <input :id="id" v-model="form.tax_id" class="field-input" dir="ltr" autocomplete="off" maxlength="40" />
                    </AppField>

                    <fieldset class="grid gap-3 sm:col-span-2 sm:grid-cols-2">
                        <legend class="mb-1 text-[13px] font-medium text-fg-2">
                            {{ t('hrm.fields.address') }}
                            <span v-if="required.has('address')" class="text-[12px] font-normal text-muted">· {{ t('hrm.fields.required') }}</span>
                            <span v-else class="font-normal text-faint">· {{ t('core.optional') }}</span>
                        </legend>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.address_line1')" :error="fieldError('address')" class="sm:col-span-2">
                            <input :id="id" v-model="form.address.line1" class="field-input" autocomplete="address-line1" maxlength="150" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.city')">
                            <input :id="id" v-model="form.address.city" class="field-input" autocomplete="address-level2" maxlength="150" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.district')">
                            <input :id="id" v-model="form.address.district" class="field-input" maxlength="150" />
                        </AppField>
                    </fieldset>

                    <fieldset class="grid gap-3 sm:col-span-2 sm:grid-cols-3">
                        <legend class="mb-1 text-[13px] font-medium text-fg-2">
                            {{ t('hrm.fields.emergency_contact') }}
                            <span v-if="required.has('emergency_contact')" class="text-[12px] font-normal text-muted">· {{ t('hrm.fields.required') }}</span>
                            <span v-else class="font-normal text-faint">· {{ t('core.optional') }}</span>
                        </legend>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.emergency_name')" :error="fieldError('emergency_contact')">
                            <input :id="id" v-model="form.emergency_contact.name" class="field-input" maxlength="100" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.emergency_relation')">
                            <input :id="id" v-model="form.emergency_contact.relation" class="field-input" maxlength="100" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('hrm.fields.emergency_phone')" :hint="t('core.words.phone_hint')">
                            <input :id="id" v-model="form.emergency_contact.phone" type="tel" class="field-input" dir="ltr" maxlength="100" placeholder="01XXXXXXXXX" />
                        </AppField>
                    </fieldset>
                </div>

                <!-- 2. The job -->
                <div v-show="step === 1" class="grid gap-4 sm:grid-cols-2">
                    <UnitPicker v-model="form.organization_id" :units="allUnits" :error="fieldError('organization_id')" />
                    <AppField v-slot="{ id }" :label="t('hrm.fields.employment_type')" :error="fieldError('employment_type')">
                        <select :id="id" v-model="form.employment_type" class="field-input">
                            <option v-for="type in opts?.employment_types ?? []" :key="type.value" :value="type.value">{{ type.label }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.joined_on')" :error="fieldError('joined_on')">
                        <DateInput :id="id" v-model="form.joined_on" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.employee_code')" :error="fieldError('employee_code')"
                        :hint="manualCode ? (codeTyped ? t('hrm.hire_page.code_typed') : t('hrm.hire_page.code_next')) : t('hrm.hire_page.code_auto')">
                        <div class="flex gap-2">
                            <input :id="id" :value="form.employee_code" class="field-input min-w-0 flex-1 font-mono" dir="ltr" maxlength="60" autocomplete="off"
                                :readonly="!manualCode" :aria-readonly="!manualCode || undefined" @input="typeCode($event.target.value)" />
                            <AppButton v-if="codeTyped" :icon="RotateCcw" size="icon" :aria-label="t('hrm.hire_page.code_reset')" :title="t('hrm.hire_page.code_reset')" @click="resetCode" />
                        </div>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.position')" :error="fieldError('position_id')" optional>
                        <div class="flex gap-2">
                            <select :id="id" v-model="form.position_id" class="field-input min-w-0 flex-1">
                                <option value="">{{ t('hrm.fields.no_position') }}</option>
                                <option v-for="position in positions.data.value?.data ?? []" :key="position.id" :value="position.id">{{ position.title }}</option>
                            </select>
                            <AppButton :icon="Plus" :aria-label="t('hrm.positions.add')" :title="t('hrm.positions.add')" size="icon" @click="newPosition.open = true" />
                        </div>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('hrm.fields.manager')" :error="fieldError('manager_id')" optional>
                        <select :id="id" v-model="form.manager_id" class="field-input">
                            <option value="">{{ t('hrm.fields.no_manager') }}</option>
                            <option v-for="person in activeManagers" :key="person.id" :value="person.id">{{ person.full_name }} ({{ person.employee_code }})</option>
                        </select>
                    </AppField>
                    <fieldset v-if="customFields.length" class="grid gap-4 border-t border-line pt-4 sm:col-span-2 sm:grid-cols-2">
                        <legend class="mb-1 text-[13px] font-medium text-fg-2">{{ t('hrm.custom.section') }}</legend>
                        <CustomFieldInputs v-model="form.custom" :fields="customFields" :errors="errors" />
                    </fieldset>
                </div>

                <!-- 3. Check and save -->
                <div v-show="step === 2" class="space-y-4">
                    <dl class="grid gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-2">
                        <div><dt class="text-muted">{{ t('hrm.fields.full_name') }}</dt><dd class="font-medium text-fg">{{ form.full_name }}</dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.employee_code') }}</dt><dd class="font-medium text-fg"><span class="font-mono" dir="ltr">{{ form.employee_code }}</span> <span class="text-[12px] font-normal text-muted">{{ codeTyped && manualCode ? t('hrm.hire_page.code_typed_short') : t('hrm.hire_page.code_next_short') }}</span></dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.branch') }}</dt><dd class="font-medium text-fg">{{ unitName(placeOf(allUnits, form.organization_id)) }}</dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.department') }}</dt><dd class="font-medium text-fg">{{ form.organization_id !== placeOf(allUnits, form.organization_id) ? departmentName(form.organization_id) : t('hrm.fields.no_department') }}</dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.position') }}</dt><dd class="font-medium text-fg">{{ (positions.data.value?.data ?? []).find((position) => position.id === form.position_id)?.title ?? t('hrm.fields.no_position') }}</dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.employment_type') }}</dt><dd class="font-medium text-fg">{{ opts?.employment_types.find((type) => type.value === form.employment_type)?.label }}</dd></div>
                        <div><dt class="text-muted">{{ t('hrm.fields.joined_on') }}</dt><dd class="font-medium text-fg">{{ formatDate(form.joined_on) }}</dd></div>
                    </dl>
                    <p class="flex flex-wrap items-center gap-2 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg-2">
                        <span>{{ probationEnds ? t('hrm.hire_page.probation', { date: formatDate(probationEnds), count: opts.probation_days.value }) : t('hrm.hire_page.no_probation') }}</span>
                        <SourceBadge v-if="opts" v-bind="opts.probation_days.source" />
                    </p>
                </div>

                <p v-if="blocking.length" class="text-[12.5px] text-warn" role="status">
                    {{ t('hrm.hire_page.missing', { fields: blocking.map(label).join(', ') }) }}
                </p>

                <div class="flex items-center justify-between gap-3 border-t border-line pt-4">
                    <AppButton v-if="step > 0" variant="ghost" :icon="ArrowLeft" @click="step -= 1">{{ t('hrm.hire_page.back') }}</AppButton>
                    <span v-else />
                    <AppButton v-if="step < 2" variant="primary" type="submit" :icon-end="ArrowRight" :disabled="blocking.length > 0">{{ t('hrm.hire_page.next') }}</AppButton>
                    <AppButton v-else variant="primary" type="submit" :icon="UserPlus" :loading="saving">{{ t('hrm.hire_page.save') }}</AppButton>
                </div>
            </form>
        </section>

        <AppDialog :open="newPosition.open" :title="t('hrm.positions.add')" @close="newPosition.open = false">
            <form id="hrm-new-position" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="addPosition">
                <AppField v-slot="{ id }" :label="t('hrm.positions.title_en')" :error="newPosition.error">
                    <input :id="id" v-model="newPosition.en" class="field-input" lang="en" maxlength="100" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('hrm.positions.title_bn')" optional>
                    <input :id="id" v-model="newPosition.bn" class="field-input" lang="bn" maxlength="100" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="newPosition.open = false">{{ t('hrm.profile.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="hrm-new-position" :loading="newPosition.saving" :disabled="!newPosition.en.trim()">{{ t('hrm.positions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
