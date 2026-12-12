<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { ArrowDown, ArrowLeft, ArrowUp, Flag, LayoutTemplate, PenLine, Plus, Trash2, Users } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { i18n, t } from '@/lib/i18n';
import { projectsApi } from '../api';

/**
 * Templates, kept by a group or a company and used at it and below;
 * switched off, never removed. Two kinds (PJ-4): a task template is a list
 * of usual steps (each due some days after the start, with its checklist);
 * a project template is a whole project's shape: its steps, milestones
 * (days after the start, a share of the price), the team's roles and how
 * long it runs. Checklist items are typed one per line in the screen's
 * language; an item left as it was keeps its other languages.
 */
const org = currentOrganization();
const calls = projectsApi(org.id);
const showAll = ref(false);
const kind = ref('tasks');
const list = useResource(() => calls.templates(showAll.value));
watch(showAll, () => list.reload());
const all = computed(() => list.data.value?.data ?? []);
const templates = computed(() => all.value.filter((template) => (template.kind ?? 'tasks') === kind.value));
const tabs = computed(() => ['tasks', 'project'].map((key) => ({
    key, label: t(`projects.templates.kinds.${key}`), count: all.value.filter((template) => (template.kind ?? 'tasks') === key).length,
})));
const keeps = computed(() => ['group', 'company'].includes(org.organization_type) && can('projects.configure'));
const ROLES = ['manager', 'member', 'viewer'];
const PRIORITIES = ['low', 'normal', 'high'];

const editing = ref(null); // null | { new: true, kind } | template
const form = reactive({ kind: 'tasks', name: {}, service: '', is_active: true, planned_days: '', steps: [], milestones: [], roles: [] });
const errors = ref({});
const saving = ref(false);
const loadingOne = ref(false);
const full = computed(() => form.kind === 'project');
const shareTotal = computed(() => form.milestones.reduce((sum, milestone) => sum + (Number(milestone.share) || 0), 0));

const blankStep = (days = 0) => ({ title: {}, due_after_days: days, priority: 'normal', checklistText: '', checklists: [], milestone: '' });

// The checklist as lines in the screen's language; unchanged lines keep their other languages.
const checklistText = (checklists) => checklists.map((texts) => texts[i18n.locale] || texts.en || '').join('\n');
function checklistOf(step) {
    return step.checklistText.split('\n').map((line) => line.trim()).filter(Boolean).map((line) => {
        const kept = step.checklists.find((texts) => (texts[i18n.locale] || texts.en) === line);
        return kept ?? { en: line, ...(i18n.locale !== 'en' ? { [i18n.locale]: line } : {}) };
    });
}

async function edit(template = null) {
    errors.value = {};
    if (!template) {
        Object.assign(form, {
            kind: kind.value, name: {}, service: '', is_active: true, planned_days: '',
            steps: [blankStep()], milestones: [], roles: [],
        });
        editing.value = { new: true };
        return;
    }
    loadingOne.value = true;
    try {
        const { data } = await calls.template(template.id);
        Object.assign(form, {
            kind: data.kind ?? 'tasks', name: { ...data.names }, service: data.service ?? '', is_active: data.is_active, planned_days: data.planned_days ?? '',
            steps: data.steps.map((step) => ({
                title: { ...step.titles }, due_after_days: step.due_after_days, priority: step.priority ?? 'normal',
                checklists: step.checklists ?? [], checklistText: checklistText(step.checklists ?? []), milestone: step.milestone ?? '',
            })),
            milestones: (data.milestones ?? []).map((milestone) => ({ title: { ...milestone.titles }, due_after_days: milestone.due_after_days, share: milestone.share_bp / 100 })),
            roles: (data.roles ?? []).map((role) => ({ role: role.role, label: { ...role.labels }, people: role.people })),
        });
        editing.value = data;
    } catch (error) {
        toast.error(error.message);
    } finally {
        loadingOne.value = false;
    }
}
function addStep() {
    form.steps.push(blankStep(form.steps[form.steps.length - 1]?.due_after_days ?? 0));
}
function move(rows, index, by) {
    const [row] = rows.splice(index, 1);
    rows.splice(index + by, 0, row);
}
// A milestone removed: steps in it go to none, steps in later ones follow their new place.
function removeMilestone(index) {
    form.milestones.splice(index, 1);
    for (const step of form.steps) {
        if (step.milestone === index + 1) step.milestone = '';
        else if (step.milestone > index + 1) step.milestone -= 1;
    }
}
function moveMilestone(index, by) {
    move(form.milestones, index, by);
    const a = index + 1;
    const b = index + 1 + by;
    for (const step of form.steps) {
        if (step.milestone === a) step.milestone = b;
        else if (step.milestone === b) step.milestone = a;
    }
}

async function save() {
    saving.value = true;
    errors.value = {};
    const body = {
        name: form.name,
        service: form.service.trim() || null,
        steps: form.steps.map((step) => ({
            title: step.title,
            due_after_days: Number(step.due_after_days) || 0,
            priority: step.priority,
            checklist: checklistOf(step),
            ...(full.value ? { milestone: step.milestone ? Number(step.milestone) : null } : {}),
        })),
        ...(full.value ? {
            planned_days: form.planned_days ? Number(form.planned_days) : null,
            milestones: form.milestones.map((milestone) => ({ title: milestone.title, due_after_days: Number(milestone.due_after_days) || 0, share_bp: Math.round((Number(milestone.share) || 0) * 100) })),
            roles: form.roles.map((role) => ({ role: role.role, label: Object.values(role.label).some(Boolean) ? role.label : null, people: Number(role.people) || 1 })),
        } : {}),
    };
    try {
        if (editing.value.new) await calls.addTemplate({ ...body, kind: form.kind });
        else await calls.updateTemplate(editing.value.id, { ...body, is_active: form.is_active, base_version: editing.value.version });
        toast.success(t('projects.templates.saved'));
        editing.value = null;
        list.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const fieldError = (name) => errors.value[name]?.[0] ?? null;
const prefixError = (prefix) => Object.entries(errors.value).find(([key]) => key.startsWith(prefix))?.[1]?.[0] ?? null;
</script>

<template>
    <PageFrame guide="projects.guide.templates" :guide-settings="{ name: 'module-settings', params: { module: 'projects' } }" :title="t('projects.templates.title')" :description="t('projects.templates.text')" width="full">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'projects' }">{{ t('projects.list.title') }}</AppButton>
            <AppButton v-if="keeps" variant="primary" :icon="Plus" @click="edit()">{{ t(`projects.templates.add_${kind}`) }}</AppButton>
        </template>

        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <AppTabs v-model="kind" :tabs="tabs" :label="t('projects.templates.title')" />
            <AppSwitch v-model="showAll" :label="t('projects.templates.show_off')" show-label />
        </div>
        <p class="mb-3 text-[13px] text-muted">{{ t(`projects.templates.kind_text.${kind}`) }}</p>

        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="4" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!templates.length" :icon="LayoutTemplate" compact :title="t(`projects.templates.empty_${kind}`)" :text="t(`projects.templates.empty_${kind}_text`)">
                <AppButton v-if="keeps" variant="primary" :icon="Plus" @click="edit()">{{ t(`projects.templates.add_${kind}`) }}</AppButton>
            </EmptyState>
            <ul v-else class="divide-y divide-line">
                <li v-for="template in templates" :key="template.id" class="flex items-center gap-3 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-[13.5px] font-medium">{{ template.name }}</span>
                        <span class="block truncate text-[12px] text-muted">
                            <template v-if="template.service">{{ template.service }}</template>
                            <template v-if="template.planned_days">{{ template.service ? ' · ' : '' }}{{ t('projects.templates.days', { days: formatNumber(template.planned_days) }) }}</template>
                            <template v-if="template.kept_by"> · {{ t('projects.templates.kept_by', { name: template.kept_by }) }}</template>
                        </span>
                    </span>
                    <AppBadge v-if="!template.is_active" tone="outline">{{ t('projects.templates.off') }}</AppBadge>
                    <AppButton v-if="keeps && template.own" size="icon-sm" variant="ghost" :icon="PenLine" :loading="loadingOne" :aria-label="t('projects.templates.edit', { name: template.name })" @click="edit(template)" />
                </li>
            </ul>
        </section>

        <AppDialog :open="editing !== null" size="lg"
            :title="editing?.new ? t(`projects.templates.add_${form.kind}`) : t('projects.templates.edit', { name: editing?.name })" @close="editing = null">
            <form id="template-form" class="space-y-5" novalidate @submit.prevent="save">
                <TranslatedFields v-model="form.name" :label="t('projects.templates.name')" :errors="errors" error-prefix="name" required :maxlength="120" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('projects.fields.service')" :hint="t('projects.templates.service_hint')" :error="fieldError('service')" optional>
                        <input :id="id" v-model="form.service" class="field-input" maxlength="120" />
                    </AppField>
                    <AppField v-if="full" v-slot="{ id }" :label="t('projects.templates.planned_days')" :hint="t('projects.templates.planned_days_hint')" :error="fieldError('planned_days')" optional>
                        <input :id="id" v-model="form.planned_days" type="number" min="1" max="3650" class="field-input" />
                    </AppField>
                </div>

                <!-- A project template's milestones (before the steps: the steps pick one). -->
                <fieldset v-if="full">
                    <legend class="mb-2 flex items-center gap-1.5 text-[13px] font-medium text-fg-2"><Flag class="size-4" aria-hidden="true" />{{ t('projects.milestones.title') }}</legend>
                    <p class="mb-2 text-[12px] text-muted">{{ t('projects.templates.milestones_hint') }}</p>
                    <ol v-if="form.milestones.length" class="space-y-3">
                        <li v-for="(milestone, index) in form.milestones" :key="index" class="rounded-xl border border-line p-3">
                            <div class="mb-2 flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                                <span class="font-semibold text-fg-2">{{ formatNumber(index + 1) }}</span>
                                <label class="ms-auto flex items-center gap-1.5">
                                    {{ t('projects.templates.after_days') }}
                                    <input v-model="milestone.due_after_days" type="number" min="0" max="3650" class="field-input w-20 py-1" />
                                </label>
                                <label class="flex items-center gap-1.5">
                                    {{ t('projects.templates.share') }}
                                    <input v-model="milestone.share" type="number" min="0" max="100" step="0.01" class="field-input w-20 py-1" />
                                    %
                                </label>
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowUp" :disabled="index === 0" :aria-label="t('projects.templates.up')" @click="moveMilestone(index, -1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowDown" :disabled="index === form.milestones.length - 1" :aria-label="t('projects.templates.down')" @click="moveMilestone(index, 1)" />
                                <AppButton size="icon-sm" variant="ghost" class="text-bad" :icon="Trash2" :aria-label="t('projects.templates.remove')" @click="removeMilestone(index)" />
                            </div>
                            <TranslatedFields v-model="milestone.title" :label="t('projects.milestones.name')" :errors="errors" :error-prefix="`milestones.${index}.title`" required :maxlength="200" />
                        </li>
                    </ol>
                    <p class="mt-2 flex flex-wrap items-center gap-3 text-[12.5px]">
                        <AppButton size="sm" :icon="Plus" @click="form.milestones.push({ title: {}, due_after_days: form.planned_days || 0, share: 0 })">{{ t('projects.milestones.add') }}</AppButton>
                        <span v-if="form.milestones.length" :class="shareTotal > 100 ? 'font-medium text-bad' : shareTotal === 100 ? 'text-ok' : 'text-muted'">
                            {{ t('projects.templates.share_total', { total: formatNumber(Math.round(shareTotal * 100) / 100) }) }}
                        </span>
                    </p>
                    <p v-if="prefixError('milestones')" class="mt-1 text-[12.5px] text-bad" role="alert">{{ prefixError('milestones') }}</p>
                </fieldset>

                <!-- A project template's team: who the project needs. -->
                <fieldset v-if="full">
                    <legend class="mb-2 flex items-center gap-1.5 text-[13px] font-medium text-fg-2"><Users class="size-4" aria-hidden="true" />{{ t('projects.templates.roles') }}</legend>
                    <p class="mb-2 text-[12px] text-muted">{{ t('projects.templates.roles_hint') }}</p>
                    <ul v-if="form.roles.length" class="space-y-2">
                        <li v-for="(role, index) in form.roles" :key="index" class="grid gap-2 rounded-xl border border-line p-3 sm:grid-cols-[auto_1fr_auto_auto] sm:items-start">
                            <select v-model="role.role" class="field-input w-auto" :aria-label="t('projects.team.role')">
                                <option v-for="name in ROLES" :key="name" :value="name">{{ t(`projects.team.roles.${name}`) }}</option>
                            </select>
                            <TranslatedFields v-model="role.label" :label="t('projects.templates.role_label')" :errors="errors" :error-prefix="`roles.${index}.label`" :maxlength="80" />
                            <label class="flex items-center gap-1.5 text-[12.5px] text-muted">
                                {{ t('projects.templates.people') }}
                                <input v-model="role.people" type="number" min="1" max="50" class="field-input w-16 py-1" />
                            </label>
                            <AppButton size="icon-sm" variant="ghost" class="text-bad" :icon="Trash2" :aria-label="t('projects.templates.remove')" @click="form.roles.splice(index, 1)" />
                        </li>
                    </ul>
                    <AppButton class="mt-2" size="sm" :icon="Plus" @click="form.roles.push({ role: 'member', label: {}, people: 1 })">{{ t('projects.templates.add_role') }}</AppButton>
                </fieldset>

                <fieldset>
                    <legend class="mb-2 text-[13px] font-medium text-fg-2">{{ t('projects.templates.steps', { count: form.steps.length, steps: formatNumber(form.steps.length) }) }}</legend>
                    <ol class="space-y-3">
                        <li v-for="(step, index) in form.steps" :key="index" class="rounded-xl border border-line p-3">
                            <div class="mb-2 flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                                <span class="font-semibold text-fg-2">{{ formatNumber(index + 1) }}</span>
                                <label class="ms-auto flex items-center gap-1.5">
                                    {{ t('projects.templates.after_days') }}
                                    <input v-model="step.due_after_days" type="number" min="0" max="3650" class="field-input w-20 py-1" />
                                </label>
                                <select v-model="step.priority" class="field-input w-auto py-1 text-[12.5px]" :aria-label="t('projects.fields.priority')">
                                    <option v-for="priority in PRIORITIES" :key="priority" :value="priority">{{ t(`projects.priorities.${priority}`) }}</option>
                                </select>
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowUp" :disabled="index === 0" :aria-label="t('projects.templates.up')" @click="move(form.steps, index, -1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowDown" :disabled="index === form.steps.length - 1" :aria-label="t('projects.templates.down')" @click="move(form.steps, index, 1)" />
                                <AppButton size="icon-sm" variant="ghost" class="text-bad" :icon="Trash2" :disabled="form.steps.length === 1" :aria-label="t('projects.templates.remove')" @click="form.steps.splice(index, 1)" />
                            </div>
                            <TranslatedFields v-model="step.title" :label="t('projects.templates.step_title')" :errors="errors" :error-prefix="`steps.${index}.title`" required :maxlength="200" />
                            <div class="mt-3 grid gap-3" :class="full && form.milestones.length ? 'sm:grid-cols-[1fr_14rem]' : ''">
                                <AppField v-slot="{ id }" :label="t('projects.checklist.title')" :hint="t('projects.templates.checklist_hint')" :error="prefixError(`steps.${index}.checklist`)" optional>
                                    <textarea :id="id" v-model="step.checklistText" rows="2" class="field-input" dir="auto"></textarea>
                                </AppField>
                                <AppField v-if="full && form.milestones.length" v-slot="{ id }" :label="t('projects.milestones.one')" :error="fieldError(`steps.${index}.milestone`)" optional>
                                    <select :id="id" v-model.number="step.milestone" class="field-input">
                                        <option value="">{{ t('projects.milestones.no_milestone') }}</option>
                                        <option v-for="(milestone, number) in form.milestones" :key="number" :value="number + 1">
                                            {{ formatNumber(number + 1) }}. {{ milestone.title[i18n.locale] || milestone.title.en || '…' }}
                                        </option>
                                    </select>
                                </AppField>
                            </div>
                        </li>
                    </ol>
                    <AppButton class="mt-3" size="sm" :icon="Plus" @click="addStep">{{ t('projects.templates.add_step') }}</AppButton>
                </fieldset>
                <AppSwitch v-if="!editing?.new" v-model="form.is_active" :label="t('projects.templates.in_use')" show-label />
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="template-form" :loading="saving" :disabled="full && shareTotal > 100">{{ t('projects.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
