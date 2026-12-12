<script setup>
import { computed, ref, watch } from 'vue';
import { CircleCheck, Flag, PenLine, Plus, ReceiptText, RotateCcw, Trash2 } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { progress } from '../lib';

/**
 * A project's milestones (PJ-3): a due day, a share of the price, and how
 * many of its tasks are done. Who runs the project's tasks adds, changes,
 * marks reached and removes them; who bills makes the milestone's draft
 * invoice in Accounting, after which it no longer changes. Amounts show
 * only to those who see the project's money (the server leaves them out
 * otherwise). Emits the list after each load (the board's filter and the
 * task dialog use it) and "billed" so the money part reads again.
 */
const props = defineProps({
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
    today: { type: String, default: '' },
    // Changes when the project's tasks change: progress is read again.
    stamp: { type: String, default: '' },
});
const emit = defineEmits(['milestones', 'billed']);

const items = ref([]);
const can = ref({ add: false, bill: false });
const state = ref('loading'); // loading | ready | error
const busy = ref(false);
const form = ref(null); // null, or { id?, version?, title, due_on, amount_minor }
const errors = ref({});
const billing = ref(null); // the milestone being billed
const issueDate = ref('');
let opId = null;

const currency = computed(() => items.value.find((item) => item.currency_code)?.currency_code ?? currentOrganization()?.settings?.currency_code ?? null);
const seesMoney = computed(() => items.value.some((item) => item.amount_minor !== null));
const totals = computed(() => ({
    planned: items.value.reduce((sum, item) => sum + (item.amount_minor ?? 0), 0),
    billed: items.value.filter((item) => item.status === 'billed').reduce((sum, item) => sum + (item.amount_minor ?? 0), 0),
}));

async function load() {
    try {
        const result = await props.calls.milestones(props.projectId);
        items.value = result.data;
        can.value = result.meta.can;
        state.value = 'ready';
        emit('milestones', items.value);
    } catch {
        state.value = 'error';
    }
}
watch(() => props.projectId, load, { immediate: true });
watch(() => props.stamp, (now, before) => before !== undefined && now !== before && load());

async function run(call) {
    if (busy.value) return null;
    busy.value = true;
    try {
        return await call();
    } catch (failure) {
        if (['version_conflict', 'milestone_not_found', 'milestone_billed'].includes(failure.code)) await load();
        return failure;
    } finally {
        busy.value = false;
    }
}

function startAdd() {
    form.value = { title: '', due_on: '', amount_minor: null };
    errors.value = {};
    opId = newOpId();
}
function startEdit(item) {
    form.value = { id: item.id, version: item.version, title: item.title, due_on: item.due_on ?? '', amount_minor: item.amount_minor };
    errors.value = {};
}

async function save() {
    const body = { title: form.value.title.trim(), due_on: form.value.due_on || null };
    // Without the money in sight, the amount is not sent (it stays as it is).
    if (seesMoney.value || !form.value.id) body.amount_minor = form.value.amount_minor ?? 0;
    const editing = !!form.value.id;
    const result = await run(() => (editing
        ? props.calls.changeMilestone(props.projectId, form.value.id, { ...body, base_version: form.value.version })
        : props.calls.addMilestone(props.projectId, { ...body, op_id: opId })));
    if (result instanceof Error) {
        errors.value = result.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(result.message);
        return;
    }
    toast.success(t(editing ? 'projects.milestones.saved' : 'projects.milestones.added', { title: result.data.title }));
    form.value = null;
    await load();
}

async function mark(item, status) {
    const result = await run(() => props.calls.markMilestone(props.projectId, item.id, status, item.version));
    if (result instanceof Error) return toast.error(result.message);
    toast.success(t(status === 'done' ? 'projects.milestones.reached' : 'projects.milestones.reopened', { title: item.title }));
    await load();
}

async function remove(item) {
    const answer = await confirmAction({
        title: t('projects.milestones.remove_title', { title: item.title }),
        message: t('projects.milestones.remove_text'),
        confirmLabel: t('projects.milestones.remove'),
        danger: true,
    });
    if (!answer) return;
    const result = await run(() => props.calls.removeMilestone(props.projectId, item.id, item.version));
    if (result instanceof Error) return toast.error(result.message);
    await load();
    // Undo: the milestone again (its tasks are put back in it by hand).
    toast.success(t('projects.milestones.removed', { title: item.title }), {
        action: { label: t('projects.team.undo'), run: () => restore(item) },
    });
}
async function restore(item) {
    const body = { title: item.title, due_on: item.due_on, op_id: newOpId() };
    if (item.amount_minor !== null) body.amount_minor = item.amount_minor;
    const result = await run(() => props.calls.addMilestone(props.projectId, body));
    if (result instanceof Error) toast.error(result.message);
    await load();
}

function startBill(item) {
    billing.value = item;
    issueDate.value = props.today;
}
async function bill() {
    const item = billing.value;
    const result = await run(() => props.calls.billMilestone(props.projectId, item.id, issueDate.value, item.version));
    if (result instanceof Error) return toast.error(result.message);
    billing.value = null;
    toast.success(t('projects.milestones.billed_toast', { title: item.title }));
    await load();
    emit('billed');
}

const fieldError = (name) => errors.value[name]?.[0] ?? null;
const tone = (item) => ({ open: item.late ? 'bad' : 'neutral', done: 'ok', billed: 'brand' }[item.status] ?? 'neutral');
</script>

<template>
    <section class="card mb-5 px-5 py-4" :aria-label="t('projects.milestones.title')">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-[14.5px] font-semibold">
                {{ t('projects.milestones.title') }}
                <span v-if="items.length" class="tabular ms-1 text-[12.5px] font-normal text-muted">{{ formatNumber(items.length) }}</span>
            </h2>
            <AppButton v-if="can.add && !form && state === 'ready'" size="sm" variant="secondary" :icon="Plus" @click="startAdd">{{ t('projects.milestones.add') }}</AppButton>
        </div>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.milestones.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.milestones.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <form v-if="form" class="mb-3 grid gap-3 rounded-xl border border-line bg-subtle/60 p-3 sm:grid-cols-[2fr_1fr_1fr]" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('projects.milestones.name')" :error="fieldError('title')">
                    <input :id="id" v-model="form.title" class="field-input" maxlength="200" :placeholder="t('projects.milestones.title_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('projects.fields.due_on')" :error="fieldError('due_on')" optional>
                    <DateInput :id="id" v-model="form.due_on" />
                </AppField>
                <AppField v-if="seesMoney || !form.id" v-slot="{ id }" :label="t('projects.milestones.amount')" :error="fieldError('amount_minor')" optional>
                    <MoneyInput :id="id" v-model="form.amount_minor" :currency="currency" />
                </AppField>
                <p class="text-[12px] text-muted sm:col-span-3">{{ t('projects.milestones.amount_hint') }}</p>
                <div class="flex gap-2 sm:col-span-3">
                    <AppButton type="submit" variant="primary" :loading="busy" :disabled="form.title.trim().length < 2">{{ form.id ? t('projects.common.save') : t('projects.milestones.add_button') }}</AppButton>
                    <AppButton type="button" variant="ghost" @click="form = null">{{ t('projects.common.cancel') }}</AppButton>
                </div>
            </form>

            <p v-if="!items.length && !form" class="text-[13px] text-muted">{{ t(can.add ? 'projects.milestones.empty' : 'projects.milestones.empty_read') }}</p>
            <template v-else-if="items.length">
                <p v-if="seesMoney && totals.planned" class="mb-2 text-[12.5px] text-muted">
                    {{ t('projects.milestones.totals', { planned: formatMoney({ amount: totals.planned, currency }), billed: formatMoney({ amount: totals.billed, currency }) }) }}
                </p>
                <ol class="space-y-2">
                    <li v-for="item in items" :key="item.id" class="rounded-xl border border-line px-3 py-2.5">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                            <Flag class="size-4 shrink-0" :class="item.status === 'open' ? 'text-faint' : 'text-ok'" aria-hidden="true" />
                            <p class="min-w-0 flex-1 text-[13.5px] font-medium" dir="auto">{{ item.title }}</p>
                            <span v-if="item.due_on" class="text-[12.5px]" :class="item.late ? 'font-medium text-bad' : 'text-muted'">
                                {{ item.late ? t('projects.task.overdue_short', { date: formatDate(item.due_on) }) : formatDate(item.due_on) }}
                            </span>
                            <span v-if="item.amount_minor !== null" class="tabular text-[13px] font-semibold">{{ formatMoney({ amount: item.amount_minor, currency: item.currency_code }) }}</span>
                            <AppBadge :tone="tone(item)">{{ t(`projects.milestones.statuses.${item.status}`) }}</AppBadge>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span class="flex min-w-[10rem] flex-1 items-center gap-2 text-[12px] text-muted">
                                <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="progress(item.progress)" aria-valuemin="0" aria-valuemax="100"
                                    :aria-label="t('projects.milestones.progress', { done: item.progress.done, total: item.progress.total })">
                                    <span class="block h-full rounded-full bg-brand" :style="{ width: `${progress(item.progress)}%` }" />
                                </span>
                                <span class="tabular">{{ item.progress.total ? t('projects.milestones.progress', { done: formatNumber(item.progress.done), total: formatNumber(item.progress.total) }) : t('projects.milestones.no_tasks') }}</span>
                            </span>
                            <span class="flex flex-wrap gap-1.5">
                                <AppButton v-if="item.can.mark && item.status === 'open'" size="sm" variant="secondary" :icon="CircleCheck" :disabled="busy" @click="mark(item, 'done')">{{ t('projects.milestones.mark_done') }}</AppButton>
                                <AppButton v-if="item.can.mark && item.status === 'done'" size="sm" variant="ghost" :icon="RotateCcw" :disabled="busy" @click="mark(item, 'open')">{{ t('projects.milestones.mark_open') }}</AppButton>
                                <AppButton v-if="item.can.bill" size="sm" variant="primary" :icon="ReceiptText" :disabled="busy" @click="startBill(item)">{{ t('projects.milestones.bill') }}</AppButton>
                                <AppButton v-if="item.can.edit" size="icon" variant="ghost" :icon="PenLine" :disabled="busy" :aria-label="t('projects.milestones.edit_name', { title: item.title })" @click="startEdit(item)" />
                                <AppButton v-if="item.can.remove" size="icon" variant="ghost" :icon="Trash2" :disabled="busy" :aria-label="t('projects.milestones.remove_name', { title: item.title })" @click="remove(item)" />
                            </span>
                        </div>
                        <p v-if="item.status === 'billed'" class="mt-1.5 text-[12px] text-muted">{{ t('projects.milestones.billed_note') }}</p>
                    </li>
                </ol>
            </template>
        </template>

        <AppDialog :open="!!billing" :title="billing ? t('projects.milestones.bill_title', { title: billing.title }) : ''" @close="billing = null">
            <form id="milestone-bill" class="grid gap-3" novalidate @submit.prevent="bill">
                <p v-if="billing" class="text-[13.5px]">{{ t('projects.milestones.bill_text', { amount: formatMoney({ amount: billing.amount_minor, currency: billing.currency_code }) }) }}</p>
                <AppField v-slot="{ id }" :label="t('projects.money.issue_date')">
                    <DateInput :id="id" v-model="issueDate" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="billing = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="milestone-bill" :loading="busy" :disabled="!issueDate">{{ t('projects.milestones.bill_button') }}</AppButton>
            </template>
        </AppDialog>
    </section>
</template>
