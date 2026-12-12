<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { DateInput, MoneyInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import ClientPicker from './ClientPicker.vue';
import { formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * Open a project, or change one. With CRM the client is one of the
 * company's contacts, a person or an organization (or a new one added there
 * from here); without CRM it is only a name. A template makes the usual tasks.
 * A project template (PJ-4) also brings its milestones (the price given is
 * shared between them), its length (the due day, when left empty) and the
 * team roles it needs: one place per person to fill.
 */
const props = defineProps({
    open: Boolean,
    project: { type: Object, default: null },
    options: { type: Object, default: null },
    calls: { type: Object, required: true },
});
const emit = defineEmits(['close', 'saved']);

const form = reactive({ name: '', client: '', picked: { contact_id: null, name: '', kind: null }, template_id: '', service: '', manager_id: '', starts_on: '', due_on: '', description: '', price_minor: null, team: [] });
// The chosen project template, read in full (its roles and milestones).
const chosen = ref(null);
const full = computed(() => chosen.value?.kind === 'project');
const currency = computed(() => currentOrganization()?.settings?.currency_code ?? null);
const errors = ref({});
const saving = ref(false);
const editing = computed(() => !!props.project);
// With CRM the client is one of its contacts (person or organization); without it, a name.
const usesCrm = computed(() => !!props.options?.uses_crm);

watch(() => props.open, (open) => {
    if (!open) return;
    const project = props.project;
    Object.assign(form, {
        name: project?.name ?? '',
        client: project?.client.name ?? '',
        picked: project?.client.contact_id ? { contact_id: project.client.contact_id, name: project.client.name, kind: project.client.kind ?? null } : { contact_id: null, name: '', kind: null },
        template_id: '',
        service: project?.service ?? '',
        manager_id: project?.manager?.id ?? '',
        starts_on: project?.starts_on ?? props.options?.today ?? '',
        due_on: project?.due_on ?? '',
        description: project?.description ?? '',
        price_minor: null,
        team: [],
    });
    chosen.value = null;
    errors.value = {};
});
const hasClient = computed(() => (usesCrm.value ? !!form.picked.contact_id : !!form.client.trim()));
// A template's service comes with it unless one is typed.
watch(() => form.template_id, async (id) => {
    const template = props.options?.templates.find((item) => item.id === id);
    if (template?.service && !form.service) form.service = template.service;
    chosen.value = null;
    form.team = [];
    if (template?.kind !== 'project') return;
    try {
        const { data } = await props.calls.template(id);
        if (form.template_id !== id) return;
        chosen.value = data;
        form.team = (data.roles ?? []).flatMap((role) => Array.from({ length: role.people }, () => ({ role: role.role, label: role.label, user_id: '' })));
    } catch (error) {
        toast.error(error.message);
    }
});

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name.trim(),
        ...(usesCrm.value ? { client_contact_id: form.picked.contact_id } : { client_name: form.client.trim() || null }),
        service: form.service.trim() || null,
        manager_id: form.manager_id || null,
        starts_on: form.starts_on,
        due_on: form.due_on || null,
        description: form.description.trim() || null,
    };
    try {
        const { data } = editing.value
            ? await props.calls.update(props.project.id, { ...body, base_version: props.project.version })
            : await props.calls.open({
                ...body,
                template_id: form.template_id || null,
                ...(full.value ? { price_minor: form.price_minor ?? null, team: form.team.filter((place) => place.user_id).map(({ user_id, role }) => ({ user_id, role })) } : {}),
            });
        toast.success(t(editing.value ? 'projects.dialog.saved' : 'projects.dialog.opened', { code: data.code }));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (error.code === 'client_needed' || error.code === 'client_unknown') errors.value = { client_name: [error.message] };
        else if (['not_teamable', 'team_full'].includes(error.code)) errors.value = { team: [error.message] };
        else if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const fieldError = (...names) => names.map((name) => errors.value[name]?.[0]).find(Boolean) ?? null;
</script>

<template>
    <AppDialog :open="open" :size="full ? 'lg' : 'md'" :title="editing ? t('projects.dialog.edit_title', { code: project.code }) : t('projects.dialog.title')" @close="emit('close')">
        <form id="project-form" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('projects.fields.name')" :error="fieldError('name')" class="sm:col-span-2">
                <input :id="id" v-model="form.name" class="field-input" maxlength="200" />
            </AppField>
            <div v-if="usesCrm" class="sm:col-span-2">
                <ClientPicker v-model="form.picked" :calls="calls" :can-add="!!options?.can.add_client" :error="fieldError('client_name', 'client_contact_id')" />
            </div>
            <AppField v-else v-slot="{ id }" :label="t('projects.fields.client')" :hint="t('projects.dialog.client_hint_plain')"
                :error="fieldError('client_name', 'client_contact_id')" class="sm:col-span-2">
                <input :id="id" v-model="form.client" class="field-input" maxlength="190" autocomplete="off" />
            </AppField>
            <AppField v-if="!editing" v-slot="{ id }" :label="t('projects.fields.template')" :hint="t('projects.dialog.template_hint')" :error="fieldError('template_id')" optional>
                <select :id="id" v-model="form.template_id" class="field-input">
                    <option value="">{{ t('projects.dialog.no_template') }}</option>
                    <optgroup v-for="kind in ['project', 'tasks'].filter((name) => (options?.templates ?? []).some((item) => (item.kind ?? 'tasks') === name))" :key="kind" :label="t(`projects.templates.kinds.${kind}`)">
                        <option v-for="template in (options?.templates ?? []).filter((item) => (item.kind ?? 'tasks') === kind)" :key="template.id" :value="template.id">{{ template.name }}</option>
                    </optgroup>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.fields.service')" :error="fieldError('service')" optional>
                <input :id="id" v-model="form.service" class="field-input" maxlength="120" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.fields.manager')" :error="fieldError('manager_id')" optional>
                <select :id="id" v-model="form.manager_id" class="field-input">
                    <option value="">{{ t('projects.common.none') }}</option>
                    <option v-for="person in options?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.fields.starts_on')" :error="fieldError('starts_on')">
                <DateInput :id="id" v-model="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('projects.fields.due_on')" :error="fieldError('due_on')" optional
                :hint="full && chosen.planned_days ? t('projects.dialog.due_from_template', { days: formatNumber(chosen.planned_days) }) : ''">
                <DateInput :id="id" v-model="form.due_on" :min="form.starts_on || undefined" />
            </AppField>
            <!-- A project template: the price its milestones share, and who fills its roles. -->
            <template v-if="full">
                <AppField v-if="chosen.milestones?.length" v-slot="{ id }" :label="t('projects.dialog.price')" :error="fieldError('price_minor')" optional class="sm:col-span-2"
                    :hint="t('projects.dialog.price_hint', { count: formatNumber(chosen.milestones.length) })">
                    <MoneyInput :id="id" v-model="form.price_minor" :currency="currency" />
                </AppField>
                <fieldset v-if="form.team.length" class="sm:col-span-2">
                    <legend class="mb-1 text-[13px] font-medium text-fg-2">{{ t('projects.dialog.team') }}</legend>
                    <p class="mb-2 text-[12px] text-muted">{{ t('projects.dialog.team_hint') }}</p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label v-for="(place, index) in form.team" :key="index" class="grid gap-1 text-[12.5px] text-muted">
                            {{ place.label || t(`projects.team.roles.${place.role}`) }}
                            <select v-model="place.user_id" class="field-input">
                                <option value="">{{ t('projects.dialog.later') }}</option>
                                <option v-for="person in options?.people ?? []" :key="person.id" :value="person.id"
                                    :disabled="person.id === form.manager_id || form.team.some((other, at) => at !== index && other.user_id === person.id)">{{ person.name }}</option>
                            </select>
                        </label>
                    </div>
                    <p v-if="fieldError('team')" class="mt-1 text-[12.5px] text-bad" role="alert">{{ fieldError('team') }}</p>
                </fieldset>
            </template>
            <AppField v-slot="{ id }" :label="t('projects.fields.description')" :error="fieldError('description')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.description" rows="3" class="field-input" maxlength="5000"></textarea>
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('projects.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="project-form" :loading="saving" :disabled="form.name.trim().length < 2 || !hasClient || !form.starts_on">
                {{ editing ? t('projects.common.save') : t('projects.dialog.open') }}
            </AppButton>
        </template>
    </AppDialog>
</template>
