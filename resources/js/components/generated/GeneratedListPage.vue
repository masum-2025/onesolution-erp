<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { History, Paperclip, Pencil, Plus, SearchX, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { api } from '@/lib/http';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { has, t } from '@/lib/i18n';
import { displayValue } from '@/lib/generatedFields';
import GeneratedEntityDialog from './GeneratedEntityDialog.vue';
import GeneratedFilesDialog from './GeneratedFilesDialog.vue';
import GeneratedApprovalDialog from './GeneratedApprovalDialog.vue';

/**
 * The list of one entity of a generated module (make:erp-module): search,
 * filters, pages, the chosen columns, and making, changing and removing
 * records (only with the module's manage permission, from its setup).
 * Everything it shows comes from the module's schema.js and its texts.
 * Blocks: a number column (numbering), a status column, filter and the
 * steps each person may take (workflow; locked records are not changed),
 * papers on a record (attachments), and approval: the deciding steps ask
 * for a note (turning down needs one), records waiting or approved are not
 * changed, and each record's decisions can be read (approval); a record in
 * the company's books shows it (ledger_posting).
 */
const props = defineProps({
    schema: { type: Object, required: true },
    entity: { type: String, required: true },
    // VB-5c: a no-code app's API ("/nocode/apps/{app}") and its setup, already fetched by its page.
    apiBase: { type: String, default: null },
    preloaded: { type: Object, default: null },
});
const ns = computed(() => props.schema.key);
const meta = computed(() => props.schema.entities.find((item) => item.name === props.entity));
// A guide that names settings also links to the module's settings page.
const guideSettings = computed(() => (has(`${ns.value}.guide.${props.entity}.settings`) ? { name: 'module-settings', params: { module: ns.value } } : null));
const base = computed(() => props.apiBase ?? `/api/organizations/${currentOrganization().id}/${props.schema.slug}`);
const listBase = computed(() => `${base.value}/${meta.value.path}`);

const setup = ref({});
const state = reactive({ loading: true, error: null, items: [], total: 0, page: 1, last: 1 });
// The blocks' own fields: shown, filtered and exported like others, never typed in.
const numberField = { name: 'number', column: 'number', type: 'text' };
const statusField = computed(() => (meta.value.workflow ? { name: 'status', column: 'status', type: 'status', options: meta.value.workflow.states } : null));
const columns = computed(() => [
    ...(meta.value.numbered ? [numberField] : []),
    ...meta.value.columns.map((name) => meta.value.fields.find((field) => field.name === name)).filter(Boolean),
    ...(statusField.value ? [statusField.value] : []),
]);
const filters = computed(() => [
    ...(statusField.value ? [statusField.value] : []),
    ...meta.value.filters.map((name) => meta.value.fields.find((field) => field.name === name)).filter(Boolean),
]);
const workflow = computed(() => meta.value.workflow ?? null);
const isLocked = (record) => Boolean(workflow.value?.locked.includes(record.status));
const approval = computed(() => meta.value.approval ?? null);
// Kept as decided (approval) or as posted to the books (ledger_posting): no change, no removal.
const canEdit = (record) => setup.value.can?.manage && !isLocked(record) && !approval.value?.kept.includes(record.status) && !record.journal_id;
const stepsFor = (record) => (workflow.value?.steps ?? []).filter((step) => step.from.includes(record.status) && setup.value.can?.[step.permission]);
const tones = computed(() => Object.fromEntries((workflow.value?.states ?? []).map((state, index) => [state, workflow.value.locked.includes(state) ? 'ok' : index === 0 ? 'neutral' : 'brand'])));
const hasActions = computed(() => Boolean(setup.value.can?.manage || meta.value.attachments || workflow.value));
// Every filter starts at '' so its select shows "…: All" rather than a blank box.
const query = reactive({ q: '', page: 1, filters: Object.fromEntries(filters.value.map((field) => [field.column, ''])) });
const ctx = computed(() => ({ t, ns: ns.value, entity: meta.value.name, currency: setup.value.currency, options: setup.value.options, employees: setup.value.employees }));

async function loadSetup() {
    try {
        setup.value = (await api(`${base.value}/setup`)).data;
    } catch {
        setup.value = {};
    }
}
async function load() {
    state.loading = true;
    state.error = null;
    try {
        const params = { page: query.page, ...(query.q.trim() ? { q: query.q.trim() } : {}), ...Object.fromEntries(Object.entries(query.filters).filter(([, value]) => value !== '')) };
        const { data, meta: info } = await api(listBase.value, { query: params });
        Object.assign(state, { items: data, total: info.total, page: info.page, last: info.last_page });
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
if (props.preloaded) setup.value = props.preloaded;
else loadSetup();
load();
let timer = null;
watch(() => query.q, () => {
    clearTimeout(timer);
    timer = setTimeout(() => { query.page = 1; load(); }, 300);
});
watch(() => query.filters, () => { query.page = 1; load(); }, { deep: true });

// Export and print: every record the search and filters find (all pages), the list's columns.
const exported = computed(() => ({
    module: ns.value,
    page: `${ns.value}.${meta.value.name}`,
    columns: columns.value.map((field) => ({
        key: field.column,
        label: t(`${ns.value}.fields.${meta.value.name}.${field.name}`),
        ...(field.type === 'money' ? { type: 'money', currency: setup.value.currency }
            : field.type === 'date' ? { type: 'date' }
                : field.type === 'integer' ? { type: 'number' }
                    : { value: (record) => displayValue(field, record[field.column], ctx.value) }),
    })),
    fetchAll: (maxRows) => fetchPages((number) => api(listBase.value, { query: {
        page: number, per_page: 100, ...(query.q.trim() ? { q: query.q.trim() } : {}), ...Object.fromEntries(Object.entries(query.filters).filter(([, value]) => value !== '')),
    } }), maxRows),
}));

const editing = ref(null);
const dialogOpen = ref(false);
function open(record) {
    editing.value = record;
    dialogOpen.value = true;
}
function saved() {
    dialogOpen.value = false;
    loadSetup();
    load();
}
const stepping = ref('');
const stepLabel = (step) => t(`${ns.value}.steps.${meta.value.name}.${step.name}`);
// Approval: deciding opens the note; the history shows each decision.
const approvalDialog = reactive({ open: false, mode: 'history', record: null, step: null });
function openDecisions(record) {
    Object.assign(approvalDialog, { open: true, mode: 'history', record, step: null });
}
function decided() {
    approvalDialog.open = false;
    load();
}
const statusLabel = (status) => (statusField.value ? displayValue(statusField.value, status, ctx.value) : status);
async function takeStep(record, step) {
    if (approval.value && [approval.value.approve, approval.value.reject].includes(step.name)) {
        Object.assign(approvalDialog, { open: true, mode: 'decide', record, step });
        return;
    }
    // A step into a locked state cannot be undone: asked first.
    if (workflow.value.locked.includes(step.to)) {
        const yes = await confirmAction({ title: t('generated.step_title', { step: t(`${ns.value}.steps.${meta.value.name}.${step.name}`) }), message: t('generated.step_locks'), confirmLabel: t(`${ns.value}.steps.${meta.value.name}.${step.name}`) });
        if (!yes) return;
    }
    stepping.value = `${record.id}:${step.name}`;
    try {
        await api(`${listBase.value}/${record.id}/steps/${step.name}`, { method: 'POST', body: { base_version: record.version } });
        toast.success(t('generated.step_done'));
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('generated.conflict') : error.message);
    } finally {
        stepping.value = '';
        load();
    }
}

const filesOf = ref(null);
const filesOpen = ref(false);
function openFiles(record) {
    filesOf.value = record;
    filesOpen.value = true;
}
const titleOf = (record) => displayValue(meta.value.fields.find((field) => field.name === meta.value.title), record[meta.value.titleColumn], ctx.value);

async function remove(record) {
    const yes = await confirmAction({ title: t('generated.remove_title', { name: displayValue(meta.value.fields.find((field) => field.name === meta.value.title), record[meta.value.titleColumn], ctx.value) }), message: t('generated.remove_text'), confirmLabel: t('generated.remove'), danger: true });
    if (!yes) return;
    try {
        await api(`${listBase.value}/${record.id}`, { method: 'DELETE', query: { base_version: record.version } });
        toast.success(t('generated.removed'));
        loadSetup();
        load();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('generated.conflict') : error.message);
        load();
    }
}
</script>

<template>
    <PageFrame :title="t(`${ns}.entities.${meta.name}.plural`)" :description="t(`${ns}.module.description`)" width="full" :export="exported" :guide="`${ns}.guide.${meta.name}`" :guide-settings="guideSettings">
        <template v-if="setup.can?.manage" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open(null)">{{ t('generated.new', { name: t(`${ns}.entities.${meta.name}.label`) }) }}</AppButton>
        </template>

        <div class="mb-4 flex flex-wrap gap-2 print:hidden">
            <input v-if="meta.search.length" v-model="query.q" type="search" class="field-input w-full sm:w-72" :placeholder="t('generated.search')" :aria-label="t('generated.search')" />
            <select v-for="field in filters" :key="field.name" v-model="query.filters[field.column]" class="field-input w-auto" :aria-label="t(`${ns}.fields.${meta.name}.${field.name}`)">
                <option value="">{{ t(`${ns}.fields.${meta.name}.${field.name}`) }}: {{ t('generated.all') }}</option>
                <template v-if="field.type === 'status'">
                    <option v-for="value in field.options" :key="value" :value="value">{{ t(`${ns}.states.${meta.name}.${value}`) }}</option>
                </template>
                <template v-else-if="field.type === 'enum'">
                    <option v-for="value in field.options" :key="value" :value="value">{{ t(`${ns}.options.${meta.name}.${field.name}.${value}`) }}</option>
                </template>
                <template v-else-if="field.type === 'boolean'">
                    <option value="1">{{ t('generated.yes') }}</option>
                    <option value="0">{{ t('generated.no') }}</option>
                </template>
                <template v-else-if="field.type === 'belongs_to'">
                    <option v-for="(title, value) in setup.options?.[field.entity] ?? {}" :key="value" :value="value">{{ title }}</option>
                </template>
                <template v-else>
                    <option v-for="(name, value) in setup.employees ?? {}" :key="value" :value="value">{{ name }}</option>
                </template>
            </select>
        </div>

        <SkeletonRows v-if="state.loading && !state.items.length" :rows="6" />
        <ErrorState v-else-if="state.error" :error="state.error" @retry="load()" />
        <section v-else-if="!state.items.length" class="card">
            <EmptyState :icon="SearchX" :title="query.q || Object.values(query.filters).some(Boolean) ? t('generated.nothing_found') : t('generated.empty', { name: t(`${ns}.entities.${meta.name}.plural`) })" />
        </section>
        <section v-else class="card overflow-x-auto">
            <!-- Phones: one card per record (the title, then label: value), not a squeezed table. -->
            <ul class="divide-y divide-line sm:hidden">
                <li v-for="record in state.items" :key="record.id" class="flex items-start gap-2 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="break-words font-medium text-fg">{{ displayValue(columns[0], record[columns[0].column], ctx) }}</p>
                        <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-[13px]">
                            <template v-for="field in columns.slice(1)" :key="field.name">
                                <dt class="text-muted">{{ t(`${ns}.fields.${meta.name}.${field.name}`) }}</dt>
                                <dd class="min-w-0 break-words" :class="['integer', 'quantity', 'money'].includes(field.type) ? 'tabular' : ''">
                                    <template v-if="field.type === 'status'">
                                <StatusBadge :status="record.status" :tones="tones">{{ displayValue(field, record.status, ctx) }}</StatusBadge>
                                <AppBadge v-if="meta.ledger && record.journal_id" class="ms-1" :tone="record.reversal_journal_id ? 'neutral' : 'ok'">{{ t(record.reversal_journal_id ? 'generated.posted_back' : 'generated.in_books') }}</AppBadge>
                            </template>
                                    <template v-else>{{ displayValue(field, record[field.column], ctx) }}</template>
                                </dd>
                            </template>
                        </dl>
                        <div v-if="stepsFor(record).length" class="mt-2 flex flex-wrap gap-1.5">
                            <AppButton v-for="step in stepsFor(record)" :key="step.name" size="sm" :loading="stepping === `${record.id}:${step.name}`" @click="takeStep(record, step)">{{ t(`${ns}.steps.${meta.name}.${step.name}`) }}</AppButton>
                        </div>
                    </div>
                    <div v-if="hasActions" class="flex shrink-0">
                        <AppButton v-if="approval" size="icon-sm" variant="ghost" :icon="History" :aria-label="t('generated.decisions_of', { name: titleOf(record) })" @click="openDecisions(record)" />
                        <AppButton v-if="meta.attachments" size="icon-sm" variant="ghost" :icon="Paperclip" :aria-label="t('generated.files_of', { name: titleOf(record) })" @click="openFiles(record)" />
                        <template v-if="canEdit(record)">
                            <AppButton size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('generated.edit', { name: t(`${ns}.entities.${meta.name}.label`) })" @click="open(record)" />
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('generated.remove')" @click="remove(record)" />
                        </template>
                    </div>
                </li>
            </ul>
            <table class="hidden w-full min-w-[560px] text-[13.5px] sm:table">
                <thead class="bg-subtle/60 text-[12px] text-muted">
                    <tr>
                        <th v-for="field in columns" :key="field.name" scope="col" class="px-4 py-2.5 text-start font-medium" :class="['integer', 'quantity', 'money'].includes(field.type) ? 'text-end' : ''">
                            {{ t(`${ns}.fields.${meta.name}.${field.name}`) }}
                        </th>
                        <th v-if="hasActions" scope="col" class="w-24"><span class="sr-only">{{ t('generated.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="record in state.items" :key="record.id">
                        <td v-for="(field, index) in columns" :key="field.name" class="px-4 py-2.5" :class="[['integer', 'quantity', 'money'].includes(field.type) ? 'tabular text-end' : '', index === 0 ? 'font-medium text-fg' : '']">
                            <template v-if="field.type === 'status'">
                                <StatusBadge :status="record.status" :tones="tones">{{ displayValue(field, record.status, ctx) }}</StatusBadge>
                                <AppBadge v-if="meta.ledger && record.journal_id" class="ms-1" :tone="record.reversal_journal_id ? 'neutral' : 'ok'">{{ t(record.reversal_journal_id ? 'generated.posted_back' : 'generated.in_books') }}</AppBadge>
                            </template>
                            <template v-else>{{ displayValue(field, record[field.column], ctx) }}</template>
                        </td>
                        <td v-if="hasActions" class="whitespace-nowrap px-2 py-1.5 text-end">
                            <AppButton v-for="step in stepsFor(record)" :key="step.name" size="sm" class="me-1" :loading="stepping === `${record.id}:${step.name}`" @click="takeStep(record, step)">{{ t(`${ns}.steps.${meta.name}.${step.name}`) }}</AppButton>
                            <AppButton v-if="approval" size="icon-sm" variant="ghost" :icon="History" :aria-label="t('generated.decisions_of', { name: titleOf(record) })" @click="openDecisions(record)" />
                            <AppButton v-if="meta.attachments" size="icon-sm" variant="ghost" :icon="Paperclip" :aria-label="t('generated.files_of', { name: titleOf(record) })" @click="openFiles(record)" />
                            <template v-if="canEdit(record)">
                                <AppButton size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('generated.edit', { name: t(`${ns}.entities.${meta.name}.label`) })" @click="open(record)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('generated.remove')" @click="remove(record)" />
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
            <footer v-if="state.last > 1" class="flex items-center justify-between border-t border-line px-4 py-2 text-[13px] text-muted print:hidden">
                <span>{{ t('generated.page', { page: formatNumber(state.page), pages: formatNumber(state.last), total: formatNumber(state.total) }) }}</span>
                <span class="flex gap-2">
                    <AppButton size="sm" :disabled="state.page <= 1" @click="query.page = state.page - 1; load()">{{ t('generated.previous') }}</AppButton>
                    <AppButton size="sm" :disabled="state.page >= state.last" @click="query.page = state.page + 1; load()">{{ t('generated.next') }}</AppButton>
                </span>
            </footer>
        </section>

        <GeneratedFilesDialog v-if="meta.attachments" :open="filesOpen" :title="filesOf ? titleOf(filesOf) : ''" :base="listBase" :record="filesOf" :can-manage="Boolean(setup.can?.manage)" :locked="filesOf ? isLocked(filesOf) : false" @close="filesOpen = false" />
        <GeneratedApprovalDialog
            v-if="approval"
            :open="approvalDialog.open"
            :mode="approvalDialog.mode"
            :title="approvalDialog.record ? titleOf(approvalDialog.record) : ''"
            :base="listBase"
            :record="approvalDialog.record"
            :step="approvalDialog.step"
            :step-label="approvalDialog.step ? stepLabel(approvalDialog.step) : ''"
            :note-required="approvalDialog.step?.name === approval.reject"
            :status-label="statusLabel"
            @close="approvalDialog.open = false"
            @done="decided"
        />
        <GeneratedEntityDialog :open="dialogOpen" :schema="schema" :entity="meta" :record="editing" :base="listBase" :setup="setup" @close="dialogOpen = false" @saved="saved" />
    </PageFrame>
</template>
