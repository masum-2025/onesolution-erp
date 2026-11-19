<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Ban, CheckCircle2, FileText, PackageCheck, Pencil, Printer, Send, Truck, XCircle } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { piecesOf, variantLabel, variantOf } from '../lib';

/**
 * One job order: the vendor, the order and stage, the rate and due day; per
 * variant what waits to go out, what was sent, what came back good or
 * spoiled, and what is still out. Pieces go out with a gate pass (printed
 * from here) and come back as the stage's pieces. Closed when nothing is
 * out; then billed once (a draft bill in Accounting). Wrong rows are voided
 * with a reason. All with factory_erp.subcontract.
 */
const route = useRoute();
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const view = useResource(() => api.jobOrder(route.params.id));
const job = computed(() => view.data.value?.data ?? null);
const open = computed(() => job.value?.status === 'open');
const money = (minor) => formatMoney({ amount: minor, currency: job.value?.currency });
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const statusTone = { open: 'brand', closed: 'ok', cancelled: 'neutral' };
const passes = computed(() => [...new Set((job.value?.moves ?? []).filter((move) => move.kind === 'send' && !move.voided_at).map((move) => move.gate_pass_no))]);
const passIndex = (no) => String(no).split('/').pop();
const busy = ref(false);
async function run(call, message) {
    busy.value = true;
    try {
        view.data.value = await call();
        if (message) toast.success(message);
        return true;
    } catch (error) {
        toast.error(error.message);
        if (error.code === 'version_conflict') view.reload();
        return false;
    } finally {
        busy.value = false;
    }
}

// Sending out and taking back: one row per variant.
const moving = ref(null); // 'send' | 'receive'
const typed = ref({});
const rows = computed(() => (job.value?.cells ?? []).filter((cell) => (moving.value === 'send' ? cell.waiting : cell.out) > 0));
const most = (cell) => (moving.value === 'send' ? cell.waiting : cell.out);
const value = (key, field) => typed.value[key]?.[field] ?? '';
const setValue = (key, field, text) => { typed.value = { ...typed.value, [key]: { ...(typed.value[key] ?? {}), [field]: text } }; };
const count = (key, field) => piecesOf(value(key, field));
const rowBad = (cell) => {
    const fields = moving.value === 'send' ? ['quantity'] : ['good', 'rejects'];
    if (fields.some((field) => count(cell.variant_key, field) === null)) return true;
    return fields.reduce((sum, field) => sum + (count(cell.variant_key, field) ?? 0), 0) > most(cell);
};
const lines = computed(() => rows.value.map((cell) => {
    const variant = variantOf(job.value.order.variant_values, cell.variant_key);
    return moving.value === 'send'
        ? { variant, quantity: count(cell.variant_key, 'quantity') ?? 0 }
        : { variant, good: count(cell.variant_key, 'good') ?? 0, rejects: count(cell.variant_key, 'rejects') ?? 0 };
}).filter((line) => (line.quantity ?? 0) + (line.good ?? 0) + (line.rejects ?? 0) > 0));
const moveReady = computed(() => lines.value.length > 0 && !rows.value.some(rowBad));
function startMove(kind) {
    moving.value = kind;
    typed.value = {};
}
async function saveMove() {
    const kind = moving.value;
    if (await run(async () => api.jobStep(job.value.id, kind, { lines: lines.value, op_id: newOpId() }), t(`factory_erp.jobs.${kind}_done`))) moving.value = null;
}

// Changing rate and due day while open.
const editing = ref(false);
const edit = reactive({ rate_minor: null, rate_bad: false, rate_per: 'piece', due_on: '', note: '' });
function startEdit() {
    Object.assign(edit, { rate_minor: job.value.rate_minor, rate_bad: false, rate_per: job.value.rate_per, due_on: job.value.due_on, note: job.value.note ?? '' });
    editing.value = true;
}
async function saveEdit() {
    const body = { base_version: job.value.version, rate_minor: edit.rate_minor, rate_per: edit.rate_per, due_on: edit.due_on, note: edit.note.trim() || null };
    if (await run(() => api.updateJobOrder(job.value.id, body), t('factory_erp.jobs.saved'))) editing.value = false;
}

// Voiding a row, closing, cancelling, billing.
const voiding = ref(null);
const cancelling = ref(false);
const reason = ref('');
async function voidRow() {
    if (await run(() => api.voidJobMove(job.value.id, voiding.value.id, { base_version: voiding.value.version, reason: reason.value.trim() }), t('factory_erp.jobs.row_voided'))) voiding.value = null;
}
async function cancelJob() {
    if (await run(() => api.jobStep(job.value.id, 'cancel', { base_version: job.value.version, reason: reason.value.trim() }), t('factory_erp.jobs.cancelled'))) cancelling.value = false;
}
const closing = ref(false);
async function closeJob() {
    if (await run(() => api.jobStep(job.value.id, 'close', { base_version: job.value.version }), t('factory_erp.jobs.closed'))) closing.value = false;
}
const billing = ref(false);
const issueDate = ref('');
async function billJob() {
    if (await run(() => api.jobStep(job.value.id, 'bill', { base_version: job.value.version, ...(issueDate.value ? { issue_date: issueDate.value } : {}) }), t('factory_erp.jobs.billed_done'))) billing.value = false;
}
</script>

<template>
    <PageFrame :title="job ? t('factory_erp.jobs.title_of', { number: job.number }) : t('factory_erp.jobs.title')" :description="job ? `${job.vendor?.name ?? ''} · ${job.stage.name}` : ''" :resource="view" width="lg" guide="factory_erp.guide.jobs" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }">
        <template v-if="job" #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-job-orders' }">{{ t('factory_erp.jobs.all') }}</AppButton>
            <AppBadge :tone="statusTone[job.status]">{{ t(`factory_erp.jobs.statuses.${job.status}`) }}</AppBadge>
            <template v-if="open">
                <AppButton variant="primary" :icon="Send" :disabled="!job.cells.some((cell) => cell.waiting > 0)" @click="startMove('send')">{{ t('factory_erp.jobs.send') }}</AppButton>
                <AppButton :icon="PackageCheck" :disabled="!job.totals.out" @click="startMove('receive')">{{ t('factory_erp.jobs.receive') }}</AppButton>
            </template>
        </template>

        <template v-if="job">
            <section class="grid gap-3 sm:grid-cols-4">
                <div class="card p-4"><p class="text-[12px] text-muted">{{ t('factory_erp.jobs.order') }}</p><RouterLink class="font-semibold text-brand hover:underline" :to="{ name: 'fac-order', params: { id: job.order.id }, query: { tab: 'stages' } }">{{ job.order.number }}</RouterLink><p class="text-[12px] text-muted">{{ job.order.style_code }}</p></div>
                <div class="card p-4"><p class="text-[12px] text-muted">{{ t('factory_erp.jobs.rate') }}</p><p class="tabular font-semibold">{{ money(job.rate_minor) }} / {{ t(`factory_erp.jobs.per.${job.rate_per}`) }}</p></div>
                <div class="card p-4">
                    <p class="text-[12px] text-muted">{{ t('factory_erp.jobs.due_on') }}</p>
                    <p class="font-semibold" :class="job.overdue ? 'text-bad' : job.due_soon ? 'text-warn' : ''">{{ day(job.due_on) }}</p>
                    <p v-if="job.overdue" class="text-[12px] text-bad">{{ t('factory_erp.jobs.late') }}</p>
                </div>
                <div class="card p-4"><p class="text-[12px] text-muted">{{ t('factory_erp.jobs.value_good') }}</p><p class="tabular font-semibold">{{ money(job.billed_minor ?? job.amount_minor) }}</p><p v-if="job.bill_id" class="text-[12px] text-ok">{{ t('factory_erp.jobs.billed') }}</p></div>
            </section>
            <p v-if="job.note" class="mt-3 text-[13px] text-muted">{{ job.note }}</p>
            <p v-if="job.cancelled_reason" class="mt-3 text-[13px] text-muted">{{ t('factory_erp.jobs.cancelled_because', { reason: job.cancelled_reason }) }}</p>

            <section class="card mt-4 overflow-x-auto">
                <table class="w-full min-w-[480px] text-[13px]">
                    <thead>
                        <tr class="border-b border-line text-[12px] text-muted">
                            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                            <th v-if="open" scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.jobs.can_send') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.jobs.sent') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.jobs.back_good') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.stages.rejects') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.jobs.out') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="cell in job.cells" :key="cell.variant_key">
                            <th scope="row" class="px-4 py-2 text-start font-medium">{{ cell.label || t('factory_erp.sheet.pieces') }}</th>
                            <td v-if="open" class="tabular px-3 py-2 text-end text-muted">{{ formatNumber(cell.waiting) }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatNumber(cell.sent) }}</td>
                            <td class="tabular px-3 py-2 text-end text-ok">{{ formatNumber(cell.good) }}</td>
                            <td class="tabular px-3 py-2 text-end" :class="cell.rejects ? 'text-bad' : 'text-muted'">{{ formatNumber(cell.rejects) }}</td>
                            <td class="tabular px-3 py-2 text-end font-semibold">{{ formatNumber(cell.out) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="card mt-4">
                <header class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                    <h2 class="min-w-0 flex-1 text-[14px] font-semibold text-fg">{{ t('factory_erp.jobs.rows') }}</h2>
                    <AppButton v-for="no in passes" :key="no" size="sm" variant="ghost" :icon="Printer" :to="{ name: 'fac-gate-pass', params: { id: job.id, pass: passIndex(no) } }">{{ t('factory_erp.jobs.gate_pass', { no }) }}</AppButton>
                </header>
                <p v-if="!job.moves.length" class="px-5 py-4 text-[13px] text-muted">{{ t('factory_erp.jobs.no_rows') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="move in job.moves" :key="move.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2.5 text-[13px]" :class="move.voided_at ? 'opacity-60' : ''">
                        <AppBadge :tone="move.kind === 'send' ? 'brand' : 'ok'">{{ t(`factory_erp.jobs.kinds.${move.kind}`) }}</AppBadge>
                        <span class="min-w-0 flex-1 truncate text-muted">
                            {{ move.label || t('factory_erp.sheet.pieces') }} · {{ day(move.moved_on) }}<span v-if="move.gate_pass_no" dir="ltr"> · {{ move.gate_pass_no }}</span>
                            <span v-if="move.voided_at"> · {{ t('factory_erp.downtime.voided_because', { reason: move.void_reason }) }}</span>
                        </span>
                        <span class="tabular font-semibold">{{ formatNumber(move.quantity) }}</span>
                        <span v-if="move.rejects" class="tabular text-bad">−{{ formatNumber(move.rejects) }}</span>
                        <AppButton v-if="open && !move.voided_at" size="sm" variant="ghost" :icon="Ban" :aria-label="t('factory_erp.cutting.void')" @click="voiding = move; reason = ''" />
                    </li>
                </ul>
            </section>

            <div class="mt-4 flex flex-wrap gap-2">
                <AppButton v-if="open" variant="ghost" :icon="Pencil" @click="startEdit">{{ t('factory_erp.jobs.edit') }}</AppButton>
                <AppButton v-if="open" :icon="CheckCircle2" :disabled="job.totals.out > 0 || !job.totals.sent" @click="closing = true">{{ t('factory_erp.jobs.close') }}</AppButton>
                <AppButton v-if="open && !job.totals.sent" variant="danger-soft" :icon="XCircle" @click="cancelling = true; reason = ''">{{ t('factory_erp.jobs.cancel') }}</AppButton>
                <AppButton v-if="job.status === 'closed' && !job.bill_id" variant="primary" :icon="FileText" @click="billing = true; issueDate = ''">{{ t('factory_erp.jobs.bill') }}</AppButton>
            </div>
            <p v-if="open && job.totals.out > 0" class="mt-2 text-[12.5px] text-muted">{{ t('factory_erp.jobs.close_hint', { n: formatNumber(job.totals.out) }) }}</p>
        </template>

        <AppDialog :open="moving !== null" :icon="moving === 'send' ? Send : PackageCheck" :title="moving === 'send' ? t('factory_erp.jobs.send') : t('factory_erp.jobs.receive')" :description="moving === 'send' ? t('factory_erp.jobs.send_text') : t('factory_erp.jobs.receive_text')" size="lg" @close="moving = null">
            <table class="w-full text-[13px]">
                <thead>
                    <tr class="text-[12px] text-muted">
                        <th scope="col" class="py-1 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                        <th scope="col" class="py-1 text-end font-medium">{{ moving === 'send' ? t('factory_erp.jobs.can_send') : t('factory_erp.jobs.out') }}</th>
                        <th v-if="moving === 'send'" scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.jobs.pieces') }}</th>
                        <template v-else>
                            <th scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.stages.good') }}</th>
                            <th scope="col" class="py-1 text-end font-medium">{{ t('factory_erp.stages.rejects') }}</th>
                        </template>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="cell in rows" :key="cell.variant_key">
                        <th scope="row" class="py-1.5 text-start font-medium">{{ variantLabel(cell.variant_key) || t('factory_erp.sheet.pieces') }}</th>
                        <td class="tabular py-1.5 text-end text-muted">{{ formatNumber(most(cell)) }}</td>
                        <td v-for="field in (moving === 'send' ? ['quantity'] : ['good', 'rejects'])" :key="field" class="py-1.5 ps-2">
                            <input :value="value(cell.variant_key, field)" class="field-input tabular ms-auto w-24 text-end" :class="rowBad(cell) ? 'border-bad' : ''" inputmode="numeric" :aria-label="`${variantLabel(cell.variant_key)} ${field}`" @input="setValue(cell.variant_key, field, $event.target.value)" />
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="rows.some(rowBad)" class="mt-2 text-[12.5px] text-bad" role="alert">{{ t('factory_erp.stages.too_many') }}</p>
            <template #footer>
                <AppButton variant="ghost" @click="moving = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!moveReady" @click="saveMove">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="editing" :icon="Pencil" :title="t('factory_erp.jobs.edit')" :description="t('factory_erp.jobs.edit_text')" @close="editing = false">
            <div class="grid gap-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.rate')"><MoneyInput :id="id" v-model="edit.rate_minor" v-model:invalid="edit.rate_bad" :currency="job?.currency" /></AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.rate_per')">
                    <select :id="id" v-model="edit.rate_per" class="field-input"><option value="piece">{{ t('factory_erp.jobs.per.piece') }}</option><option value="dozen">{{ t('factory_erp.jobs.per.dozen') }}</option></select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.due_on')"><DateInput :id="id" v-model="edit.due_on" /></AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.note')"><input :id="id" v-model="edit.note" class="field-input" maxlength="300" /></AppField>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="editing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!(edit.rate_minor > 0) || edit.rate_bad || !edit.due_on" @click="saveEdit">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="voiding !== null" tone="bad" confirm :icon="Ban" :title="t('factory_erp.jobs.void_title')" :description="voiding?.kind === 'receive' ? t('factory_erp.jobs.void_receive_text') : t('factory_erp.jobs.void_send_text')" @close="voiding = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')"><input :id="id" v-model="reason" class="field-input" maxlength="300" /></AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="reason.trim().length < 3" @click="voidRow">{{ t('factory_erp.cutting.void') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="cancelling" tone="bad" confirm :icon="XCircle" :title="t('factory_erp.jobs.cancel_title')" :description="t('factory_erp.jobs.cancel_text')" @close="cancelling = false">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')"><input :id="id" v-model="reason" class="field-input" maxlength="300" /></AppField>
            <template #footer>
                <AppButton variant="ghost" @click="cancelling = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="reason.trim().length < 3" @click="cancelJob">{{ t('factory_erp.jobs.cancel') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="closing" confirm :icon="CheckCircle2" :title="t('factory_erp.jobs.close_title')" :description="t('factory_erp.jobs.close_text')" @close="closing = false">
            <template #footer>
                <AppButton variant="ghost" @click="closing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" @click="closeJob">{{ t('factory_erp.jobs.close') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="billing" :icon="Truck" :title="t('factory_erp.jobs.bill')" :description="t('factory_erp.jobs.bill_text')" @close="billing = false">
            <AppField v-slot="{ id }" :label="t('factory_erp.jobs.bill_date')" :hint="t('factory_erp.jobs.bill_date_hint')"><DateInput :id="id" v-model="issueDate" /></AppField>
            <template #footer>
                <AppButton variant="ghost" @click="billing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" @click="billJob">{{ t('factory_erp.jobs.bill') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
