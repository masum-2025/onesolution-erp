<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, CalendarCheck, CalendarClock, Check, Factory, FilePen, PackagePlus, RefreshCw, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, DateInput, MoneyInput, PageFrame, confirmAction, localToday, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatQuantity } from '@/lib/quantities';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import VariantGrid from '../components/VariantGrid.vue';
import { day, firstError, linesFrom, money, quantitiesOf, statusTone, variantsOf } from '../lib';

/**
 * One buyer's order (the factory's) as the merchandiser sees it: the
 * buyer's amendments with the reason and old and new values (approved by
 * someone else where the rule says so), the TNA milestones with their state
 * (late, due soon, waiting, done; colour always with its word), and the
 * material booking (a requisition in Purchasing). Buttons show only what
 * this reader may do; the server checks each again.
 */
const merchandising = merchandisingApi(currentOrganization().id);
const route = useRoute();
const record = useResource(() => merchandising.order(route.params.id));
const order = computed(() => record.data.value?.data ?? null);
const lookups = useResource(() => merchandising.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const tasks = computed(() => order.value?.tna?.tasks ?? []);
const busy = ref(null);
const style = computed(() => (order.value ? { variant_values: order.value.variant_values } : null));

async function run(name, call, done) {
    busy.value = name;
    try {
        await call();
        toast.success(done);
        record.reload();
        return true;
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
        return false;
    } finally {
        busy.value = null;
    }
}

// Amendment: reason plus what the buyer changed.
const amending = ref(false);
const amendment = reactive({ reason: '', ship_on: '', unit_price_minor: null, po_number: '', pieces: false, quantities: {} });
const amendErrors = ref({});
const amendOpId = ref(newOpId());

function openAmend() {
    Object.assign(amendment, {
        reason: '', ship_on: order.value.ship_on ?? '', unit_price_minor: order.value.unit_price_minor, po_number: order.value.po_number ?? '',
        pieces: false, quantities: quantitiesOf(order.value.lines),
    });
    amendErrors.value = {};
    amendOpId.value = newOpId();
    amending.value = true;
}

async function saveAmend() {
    const body = {
        base_version: order.value.version, reason: amendment.reason.trim(), ship_on: amendment.ship_on, unit_price_minor: amendment.unit_price_minor,
        po_number: amendment.po_number.trim() || null, op_id: amendOpId.value,
    };
    if (amendment.pieces) {
        body.lines = linesFrom(variantsOf(style.value), amendment.quantities);
        if (!body.lines.length) {
            amendErrors.value = { lines: [t('merchandising.grid.none')] };
            return;
        }
    }
    busy.value = 'amend';
    amendErrors.value = {};
    try {
        await merchandising.amend(order.value.id, body);
        toast.success(t('merchandising.order.done.amend'));
        amending.value = false;
        record.reload();
    } catch (error) {
        amendErrors.value = error.errors ?? {};
        if (!Object.keys(amendErrors.value).length) toast.error(error.message);
        if (error.code === 'version_conflict') record.reload();
    } finally {
        busy.value = null;
    }
}

async function decide(row, name) {
    const confirmed = await confirmAction({
        title: t(`merchandising.order.confirm.${name}_title`), message: t(`merchandising.order.confirm.${name}_text`),
        confirmLabel: t(`merchandising.steps.${name}`), reason: name === 'reject' ? 'required' : 'none', danger: name === 'reject',
    });
    if (!confirmed) return;
    await run(`${row.id}-${name}`, () => merchandising.amendmentStep(row.id, name, { base_version: row.version, ...(name === 'reject' ? { reason: confirmed.reason } : {}) }),
        t(`merchandising.order.done.${name}`));
}

// TNA: made from a template, re-planned to the ship date now.
const planning = ref(false);
const templateId = ref('');
function openPlan() {
    const preset = (look.value?.tna_templates ?? []).find((template) => template.code === String(look.value?.default_tna_template ?? '').toUpperCase());
    templateId.value = preset?.id ?? look.value?.tna_templates?.[0]?.id ?? '';
    planning.value = true;
}
async function savePlan() {
    if (await run('plan', () => merchandising.plan(order.value.id, { template_id: templateId.value || null, op_id: newOpId() }), t('merchandising.order.done.plan'))) planning.value = false;
}
async function replan() {
    const confirmed = await confirmAction({ title: t('merchandising.order.confirm.replan_title'), message: t('merchandising.order.confirm.replan_text', { date: day(order.value.ship_on) }), confirmLabel: t('merchandising.steps.replan') });
    if (confirmed) await run('replan', () => merchandising.replan(order.value.id, { base_version: order.value.tna.version }), t('merchandising.order.done.replan'));
}

// A milestone: done (actual date), note; owner and planned date for merchandisers.
const editingTask = ref(null);
const task = reactive({ actual_on: '', note: '', owner_id: '', planned_on: '' });
const taskErrors = ref({});
const manages = computed(() => can('merchandising.manage'));
function openTask(row) {
    Object.assign(task, { actual_on: row.actual_on ?? '', note: row.note ?? '', owner_id: row.owner_id ?? '', planned_on: row.planned_on });
    taskErrors.value = {};
    editingTask.value = row;
}
async function saveTask() {
    const row = editingTask.value;
    const body = { base_version: row.version, actual_on: task.actual_on || null, note: task.note.trim() || null };
    if (manages.value) Object.assign(body, { owner_id: task.owner_id || null, planned_on: task.planned_on });
    busy.value = 'task';
    taskErrors.value = {};
    try {
        await merchandising.updateTask(row.id, body);
        toast.success(t('merchandising.common.saved'));
        editingTask.value = null;
        record.reload();
    } catch (error) {
        taskErrors.value = error.errors ?? {};
        if (!Object.keys(taskErrors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
const doneToday = (row) => run(`${row.id}-done`, () => merchandising.updateTask(row.id, { base_version: row.version, actual_on: localToday() }), t('merchandising.tna.marked_done'));

// Materials booked through Purchasing.
const booking = ref(false);
const neededBy = ref('');
async function saveBooking() {
    if (await run('book', () => merchandising.book(order.value.id, { needed_by: neededBy.value || null }), t('merchandising.order.done.book'))) booking.value = false;
}

const changeText = (field, change) => {
    if (field === 'ship_on') return `${day(change.old)} → ${day(change.new)}`;
    if (field === 'unit_price_minor') return `${money(change.old, order.value.currency)} → ${money(change.new, order.value.currency)}`;
    return `${change.old ?? '—'} → ${change.new ?? '—'}`;
};

// Print and export: the TNA milestones.
const exported = computed(() => (order.value?.tna ? {
    module: 'merchandising',
    page: 'merchandising.order',
    subtitle: [order.value.number, order.value.buyer, order.value.style_code, day(order.value.ship_on)].filter(Boolean).join(' · '),
    columns: [
        { key: 'name', label: t('merchandising.tna.milestone') },
        { key: 'department', label: t('merchandising.tna.department') },
        { key: 'planned_on', label: t('merchandising.tna.planned_on'), type: 'date' },
        { key: 'actual_on', label: t('merchandising.tna.actual_on'), type: 'date' },
        { key: 'owner', label: t('merchandising.tna.owner') },
        { key: 'state', label: t('merchandising.fields.status'), value: (row) => t(`merchandising.state.${row.state}`) },
    ],
    rows: tasks.value,
} : null));
</script>

<template>
    <PageFrame guide="merchandising.guide.order" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }"
               :title="order ? `${order.buyer ?? ''} · ${order.style_code ?? ''}` : t('merchandising.order.title')" :description="order ? `${order.number}${order.po_number ? ` · ${order.po_number}` : ''}` : ''"
               :resource="record" :skeleton-rows="8" width="xl" :export="exported" :not-found="{ icon: Factory, title: t('merchandising.order.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'merchandising-orders' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('merchandising.orders.title') }}</AppButton>
        </template>
        <template v-if="order" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(order.status)" dot>{{ t(`merchandising.order_status.${order.status}`) }}</AppBadge></span>
        </template>
        <template v-if="order" #actions>
            <div class="flex flex-wrap gap-2 print:hidden">
                <AppButton v-if="order.can.amend" variant="primary" :icon="FilePen" @click="openAmend">{{ t('merchandising.order.amend') }}</AppButton>
                <AppButton v-if="order.can.plan" variant="secondary" :icon="CalendarClock" @click="openPlan">{{ t('merchandising.order.plan') }}</AppButton>
                <AppButton v-if="order.tna?.can?.replan && order.tna.ship_on !== order.ship_on" variant="secondary" :icon="RefreshCw" :loading="busy === 'replan'" @click="replan">{{ t('merchandising.steps.replan') }}</AppButton>
                <AppButton v-if="order.can.book" variant="secondary" :icon="PackagePlus" @click="booking = true">{{ t('merchandising.order.book') }}</AppButton>
            </div>
        </template>

        <template v-if="order">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.ship_on') }}</p><p class="text-[14px] font-medium">{{ day(order.ship_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.quantity') }}</p><p class="tabular text-[14px] font-medium">{{ order.pieces }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.unit_price') }}</p><p class="text-[14px] font-medium">{{ money(order.unit_price_minor, order.currency) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.total') }}</p><p class="text-[14px] font-medium">{{ money(order.value_minor, order.currency) }}</p></div>
            </section>

            <p v-if="order.tna && order.tna.ship_on !== order.ship_on" class="mb-4 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn print:hidden" role="status">{{ t('merchandising.order.ship_moved', { plan: day(order.tna.ship_on), order: day(order.ship_on) }) }}</p>

            <section class="card mb-5">
                <h2 class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3 text-[14.5px] font-semibold">
                    <span class="flex-1">{{ t('merchandising.tna.title') }}</span>
                    <template v-if="order.tna">
                        <AppBadge v-if="order.tna.counts.late" tone="bad" dot>{{ t('merchandising.orders.late', { count: order.tna.counts.late }) }}</AppBadge>
                        <AppBadge v-if="order.tna.counts.due" tone="warn" dot>{{ t('merchandising.orders.due', { count: order.tna.counts.due }) }}</AppBadge>
                    </template>
                </h2>
                <p v-if="!order.tna" class="px-5 py-4 text-[13px] text-muted">{{ t('merchandising.order.no_tna') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in tasks" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}<template v-if="row.is_critical"> · <span class="text-[12px] text-bad">{{ t('merchandising.tna.critical') }}</span></template></span>
                            <span class="block text-[12.5px] text-muted">
                                {{ t('merchandising.tna.planned', { date: day(row.planned_on) }) }}<template v-if="row.actual_on"> · {{ t('merchandising.tna.actual', { date: day(row.actual_on) }) }}</template>
                                <template v-if="row.department"> · {{ row.department }}</template><template v-if="row.owner"> · {{ row.owner }}</template>
                            </span>
                            <span v-if="row.note" class="block text-[12.5px] text-muted">{{ row.note }}</span>
                        </span>
                        <AppBadge :tone="statusTone(row.state)" dot>{{ t(`merchandising.state.${row.state}`) }}</AppBadge>
                        <span v-if="row.can.edit" class="flex gap-1.5 print:hidden">
                            <AppButton v-if="!row.actual_on" size="sm" variant="secondary" :icon="CalendarCheck" :loading="busy === `${row.id}-done`" @click="doneToday(row)">{{ t('merchandising.tna.done_today') }}</AppButton>
                            <AppButton size="sm" variant="ghost" :icon="FilePen" :aria-label="t('merchandising.common.edit')" @click="openTask(row)">{{ t('merchandising.common.edit') }}</AppButton>
                        </span>
                    </li>
                </ul>
            </section>

            <section class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('merchandising.order.amendments') }}</h2>
                <p v-if="!order.amendments.length" class="px-5 py-4 text-[13px] text-muted">{{ t('merchandising.order.no_amendments') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in order.amendments" :key="row.id" class="px-5 py-3">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ t('merchandising.order.amendment_no', { n: row.sequence }) }} · {{ row.reason }}</span>
                                <span class="block text-[12.5px] text-muted">{{ row.requester ?? '—' }}</span>
                            </span>
                            <AppBadge :tone="statusTone(row.status)" dot>{{ t(`merchandising.status.${row.status}`) }}</AppBadge>
                        </div>
                        <ul class="mt-2 grid gap-1 text-[13px]">
                            <li v-for="(change, field) in row.changes" :key="field"><span class="text-muted">{{ t(`merchandising.order.change.${field}`) }}:</span> <span class="tabular">{{ changeText(field, change) }}</span></li>
                        </ul>
                        <p v-if="row.reject_reason" class="mt-2 text-[12.5px] text-bad">{{ t('merchandising.order.rejected_because', { reason: row.reject_reason }) }}</p>
                        <div v-if="row.can.approve || row.can.reject" class="mt-3 flex flex-wrap gap-2 print:hidden">
                            <AppButton v-if="row.can.approve" size="sm" variant="primary" :icon="Check" :loading="busy === `${row.id}-approve`" @click="decide(row, 'approve')">{{ t('merchandising.steps.approve') }}</AppButton>
                            <AppButton v-if="row.can.reject" size="sm" variant="ghost" :icon="X" @click="decide(row, 'reject')">{{ t('merchandising.steps.reject_amendment') }}</AppButton>
                        </div>
                    </li>
                </ul>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('merchandising.order.materials') }}</h2>
                <p v-if="!order.booking" class="px-5 py-4 text-[13px] text-muted">{{ order.can.book ? t('merchandising.order.not_booked') : t('merchandising.order.booking_off') }}</p>
                <div v-else class="px-5 py-4 text-[13.5px]">
                    <p class="font-medium">
                        {{ t('merchandising.order.booked_as', { number: order.booking.requisition_number ?? '—' }) }}
                        <AppBadge v-if="order.booking.requisition_status" class="ms-2" tone="brand">{{ t('merchandising.order.requisition_status', { status: t(`merchandising.status.${order.booking.requisition_status}`) }) }}</AppBadge>
                    </p>
                    <ul class="mt-2 grid gap-1 text-[13px] text-muted">
                        <li v-for="line in order.booking.lines" :key="line.item_id" class="tabular">{{ t('merchandising.order.booked_line', { asked: formatQuantity(line.quantity_milli), ordered: formatQuantity(line.ordered_milli) }) }}</li>
                    </ul>
                </div>
            </section>
        </template>

        <AppDialog :open="amending" :title="t('merchandising.order.amend')" :description="t('merchandising.order.amend_text')" :icon="FilePen" @close="amending = false">
            <form id="merchandising-amend" class="grid gap-4" novalidate @submit.prevent="saveAmend">
                <AppField v-slot="{ id }" :label="t('merchandising.order.reason')" :error="firstError(amendErrors, 'reason')">
                    <input :id="id" v-model="amendment.reason" class="field-input" maxlength="500" :placeholder="t('merchandising.order.reason_hint')" />
                </AppField>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.ship_on')" :error="firstError(amendErrors, 'ship_on')"><DateInput :id="id" v-model="amendment.ship_on" /></AppField>
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.unit_price')" :error="firstError(amendErrors, 'unit_price_minor')"><MoneyInput :id="id" v-model="amendment.unit_price_minor" :currency="order?.currency" /></AppField>
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.po_number')" :error="firstError(amendErrors, 'po_number')" optional><input :id="id" v-model="amendment.po_number" class="field-input" maxlength="60" dir="auto" /></AppField>
                </div>
                <AppSwitch v-model="amendment.pieces" show-label :label="t('merchandising.order.change_pieces')" />
                <VariantGrid v-if="amendment.pieces" v-model="amendment.quantities" :style="style" :error="firstError(amendErrors, 'lines')" />
                <p v-if="look?.amendment_approval" class="rounded-xl bg-subtle px-4 py-3 text-[12.5px] text-muted">{{ t('merchandising.order.needs_approval') }}</p>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="amending = false">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="merchandising-amend" :loading="busy === 'amend'">{{ t('merchandising.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="planning" :title="t('merchandising.order.plan')" :description="t('merchandising.order.plan_text')" :icon="CalendarClock" @close="planning = false">
            <p v-if="look && !look.tna_templates.length" class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted">
                {{ t('merchandising.order.no_templates') }}
                <RouterLink v-if="can('merchandising.manage')" :to="{ name: 'merchandising-tna-templates' }" class="font-medium text-brand-text underline">{{ t('merchandising.templates.title') }}</RouterLink>
            </p>
            <AppField v-else v-slot="{ id }" :label="t('merchandising.fields.tna_template')">
                <select :id="id" v-model="templateId" class="field-input">
                    <option v-for="template in look?.tna_templates ?? []" :key="template.id" :value="template.id">{{ template.name }}</option>
                </select>
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="planning = false">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" :disabled="!templateId" :loading="busy === 'plan'" @click="savePlan">{{ t('merchandising.order.plan') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!editingTask" :title="editingTask?.name ?? ''" :description="t('merchandising.tna.edit_text')" :icon="CalendarCheck" @close="editingTask = null">
            <form id="merchandising-task" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveTask">
                <AppField v-slot="{ id }" :label="t('merchandising.tna.actual_on')" :error="firstError(taskErrors, 'actual_on')" optional :hint="t('merchandising.tna.actual_hint')"><DateInput :id="id" v-model="task.actual_on" /></AppField>
                <AppField v-if="manages" v-slot="{ id }" :label="t('merchandising.tna.planned_on')" :error="firstError(taskErrors, 'planned_on')"><DateInput :id="id" v-model="task.planned_on" /></AppField>
                <AppField v-if="manages" v-slot="{ id }" :label="t('merchandising.tna.owner')" :error="firstError(taskErrors, 'owner_id')" optional class="sm:col-span-2">
                    <select :id="id" v-model="task.owner_id" class="field-input">
                        <option value="">{{ t('merchandising.tna.no_owner') }}</option>
                        <option v-for="person in look?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.note')" :error="firstError(taskErrors, 'note')" optional class="sm:col-span-2">
                    <input :id="id" v-model="task.note" class="field-input" maxlength="500" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editingTask = null">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="merchandising-task" :loading="busy === 'task'">{{ t('merchandising.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="booking" :title="t('merchandising.order.book')" :description="t('merchandising.order.book_text')" :icon="PackagePlus" @close="booking = false">
            <AppField v-slot="{ id }" :label="t('merchandising.order.needed_by')" optional><DateInput :id="id" v-model="neededBy" /></AppField>
            <template #footer>
                <AppButton variant="ghost" @click="booking = false">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" :icon="PackagePlus" :loading="busy === 'book'" @click="saveBooking">{{ t('merchandising.order.book') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
