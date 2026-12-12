<script setup>
import { computed, ref, watch } from 'vue';
import { Check, Clock, LockOpen, PenLine, Plus, ReceiptText, Trash2, Undo2 } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { hoursText, timeTone } from '../lib';
import LogTimeDialog from './LogTimeDialog.vue';

/**
 * A project's time (PJ-6). Everyone on the team writes their own; who runs
 * the project sees everyone's, approves or returns what was sent, and
 * unlocks approved time with a reason; who bills sets the hourly rate and
 * bills approved billable hours as a draft invoice in Accounting. Money
 * shows only to them (the server leaves it out otherwise). With `taskId`
 * only that task's time, smaller, inside the task panel.
 */
const props = defineProps({
    project: { type: Object, required: true }, // { id, code, name, version, task_list }
    calls: { type: Object, required: true },
    taskId: { type: String, default: null },
    today: { type: String, default: '' },
});
const emit = defineEmits(['billed', 'rate', 'changed']);

const entries = ref([]);
const meta = ref(null);
const state = ref('loading'); // loading | ready | error
const busy = ref(false);
const showAll = ref(false);
const picked = ref([]);
const logging = ref(null); // null, or { entry? }
const asking = ref(null); // null, or { kind: 'return' | 'unlock', ids?, entry?, text }
const rating = ref(null); // null, or { amount }
const billing = ref(null); // null, or { day }

const compact = computed(() => !!props.taskId);
const shown = computed(() => (compact.value ? entries.value.filter((entry) => entry.task?.id === props.taskId) : entries.value));
const listed = computed(() => (showAll.value ? shown.value : shown.value.slice(0, 15)));
const waiting = computed(() => entries.value.filter((entry) => entry.can.approve));
const total = computed(() => shown.value.reduce((sum, entry) => sum + entry.minutes, 0));
const toBill = computed(() => (meta.value?.summary ?? []).reduce((sum, row) => sum + row.to_bill, 0));
const rate = computed(() => meta.value?.rate ?? null);
const places = computed(() => [{
    id: props.project.id, code: props.project.code, name: props.project.name,
    tasks: (props.project.task_list ?? []).map((task) => ({ id: task.id, title: task.title })),
}]);
const today = computed(() => meta.value?.today ?? props.today);

async function load() {
    try {
        const result = await props.calls.time(props.project.id);
        entries.value = result.data;
        meta.value = result.meta;
        picked.value = picked.value.filter((id) => result.data.some((entry) => entry.id === id && entry.can.approve));
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}
watch(() => props.project.id, load, { immediate: true });

async function run(call) {
    if (busy.value) return null;
    busy.value = true;
    try {
        return await call();
    } catch (failure) {
        if (['version_conflict', 'time_not_found', 'time_locked', 'time_billed', 'time_not_waiting'].includes(failure.code)) await load();
        return failure;
    } finally {
        busy.value = false;
    }
}

async function remove(entry) {
    const answer = await confirmAction({
        title: t('projects.time.remove_title'),
        message: t('projects.time.remove_text', { time: hoursText(entry.minutes), date: formatDate(entry.worked_on) }),
        confirmLabel: t('projects.time.remove'),
        danger: true,
    });
    if (!answer) return;
    const result = await run(() => props.calls.removeTime(entry.project_id, entry.id, entry.version));
    if (result instanceof Error) return toast.error(result.message);
    await load();
    // Undo: the same time written again.
    toast.success(t('projects.time.removed'), { action: { label: t('projects.team.undo'), run: () => restore(entry) } });
}
async function restore(entry) {
    const result = await run(() => props.calls.logTime(entry.project_id, {
        worked_on: entry.worked_on, minutes: entry.minutes, task_id: entry.task?.id ?? null, note: entry.note, billable: entry.billable, op_id: newOpId(),
    }));
    if (result instanceof Error) toast.error(result.message);
    await load();
}

async function approve(ids) {
    const result = await run(() => props.calls.approveTime(props.project.id, ids));
    if (result instanceof Error) return toast.error(result.message);
    toast.success(t('projects.time.approved', { count: formatNumber(result.data.length) }));
    picked.value = [];
    await load();
    emit('changed');
}

async function answer() {
    const ask = asking.value;
    const text = ask.text.trim();
    const result = await run(() => (ask.kind === 'return'
        ? props.calls.returnTime(props.project.id, ask.ids, text)
        : props.calls.unlockTime(props.project.id, ask.entry.id, ask.entry.version, text)));
    if (result instanceof Error) return toast.error(result.message);
    asking.value = null;
    picked.value = [];
    toast.success(t(ask.kind === 'return' ? 'projects.time.returned' : 'projects.time.unlocked'));
    await load();
    emit('changed');
}

async function saveRate() {
    const result = await run(() => props.calls.setRate(props.project.id, rating.value.amount || null, props.project.version));
    if (result instanceof Error) return toast.error(result.message);
    rating.value = null;
    toast.success(t('projects.time.rate_saved'));
    emit('rate');
    await load();
}

async function bill() {
    const result = await run(() => props.calls.billTime(props.project.id, billing.value.day));
    if (result instanceof Error) return toast.error(result.message);
    billing.value = null;
    toast.success(t('projects.time.billed', { amount: formatMoney({ amount: result.data.invoice.total_minor, currency: rate.value?.currency_code }) }));
    await load();
    emit('billed');
}

function toggle(id) {
    picked.value = picked.value.includes(id) ? picked.value.filter((item) => item !== id) : [...picked.value, id];
}
const estimate = computed(() => (rate.value?.hourly_rate_minor ? Math.round((toBill.value * rate.value.hourly_rate_minor) / 60) : 0));
</script>

<template>
    <section :class="compact ? '' : 'card mb-5 px-5 py-4'" :aria-label="t('projects.time.title')">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <component :is="compact ? 'h3' : 'h2'" :class="compact ? 'text-[13px] font-semibold text-fg-2' : 'text-[14.5px] font-semibold'">
                {{ t('projects.time.title') }}
                <span v-if="total" class="tabular ms-1 text-[12.5px] font-normal text-muted">{{ t('projects.time.hours', { time: hoursText(total) }) }}</span>
            </component>
            <span v-if="state === 'ready'" class="flex flex-wrap gap-1.5">
                <AppButton v-if="!compact && rate" size="sm" variant="ghost" :disabled="!meta.can.rate" @click="rating = { amount: rate.hourly_rate_minor }">
                    {{ rate.hourly_rate_minor ? t('projects.time.rate_is', { amount: formatMoney({ amount: rate.hourly_rate_minor, currency: rate.currency_code }) }) : t('projects.time.rate_none') }}
                </AppButton>
                <AppButton v-if="!compact && meta.can.bill && toBill" size="sm" variant="secondary" :icon="ReceiptText" @click="billing = { day: today }">{{ t('projects.time.bill') }}</AppButton>
                <AppButton v-if="meta.can.log" size="sm" variant="secondary" :icon="Plus" @click="logging = {}">{{ t('projects.time.log') }}</AppButton>
            </span>
        </div>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.time.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.time.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <!-- Per person (who sees everyone's time). -->
            <div v-if="!compact && meta.summary.length && (meta.summary.length > 1 || meta.can.approve)" class="mb-3 overflow-x-auto">
                <table class="w-full text-[12.5px]">
                    <thead class="text-muted">
                        <tr>
                            <th class="py-1 text-start font-medium">{{ t('projects.time.person') }}</th>
                            <th class="py-1 text-end font-medium">{{ t('projects.time.col_all') }}</th>
                            <th class="py-1 text-end font-medium">{{ t('projects.time.col_billable') }}</th>
                            <th class="py-1 text-end font-medium">{{ t('projects.time.col_waiting') }}</th>
                            <th class="py-1 text-end font-medium">{{ t('projects.time.col_to_bill') }}</th>
                        </tr>
                    </thead>
                    <tbody class="tabular">
                        <tr v-for="row in meta.summary" :key="row.user_id" class="border-t border-line">
                            <td class="py-1.5" dir="auto">{{ row.name }}</td>
                            <td class="py-1.5 text-end">{{ hoursText(row.minutes) }}</td>
                            <td class="py-1.5 text-end">{{ hoursText(row.billable) }}</td>
                            <td class="py-1.5 text-end" :class="row.waiting ? 'font-medium text-warn' : ''">{{ hoursText(row.waiting) }}</td>
                            <td class="py-1.5 text-end">{{ hoursText(row.to_bill) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Sent for approval. -->
            <div v-if="!compact && waiting.length" class="mb-3 rounded-xl border border-warn/40 bg-warn-soft/40 p-3">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-[13px] font-medium">{{ t('projects.time.waiting', { count: formatNumber(waiting.length) }) }}</p>
                    <span class="flex flex-wrap gap-1.5">
                        <AppButton size="sm" variant="primary" :icon="Check" :disabled="busy || !picked.length" @click="approve(picked)">{{ t('projects.time.approve_picked', { count: formatNumber(picked.length) }) }}</AppButton>
                        <AppButton size="sm" variant="ghost" :icon="Undo2" :disabled="busy || !picked.length" @click="asking = { kind: 'return', ids: [...picked], text: '' }">{{ t('projects.time.return_picked') }}</AppButton>
                    </span>
                </div>
                <label class="mb-1 flex items-center gap-2 text-[12.5px] text-muted">
                    <input type="checkbox" :checked="picked.length === waiting.length" @change="picked = picked.length === waiting.length ? [] : waiting.map((entry) => entry.id)" />
                    {{ t('projects.time.pick_all') }}
                </label>
                <ul class="space-y-1">
                    <li v-for="entry in waiting" :key="entry.id">
                        <label class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px]">
                            <input type="checkbox" :checked="picked.includes(entry.id)" @change="toggle(entry.id)" />
                            <span class="tabular font-medium">{{ hoursText(entry.minutes) }}</span>
                            <span dir="auto">{{ entry.user.name }}</span>
                            <span class="text-muted">{{ formatDate(entry.worked_on) }}</span>
                            <span class="min-w-0 truncate text-muted" dir="auto">{{ entry.task?.title ?? t('projects.time.whole_project') }}</span>
                        </label>
                    </li>
                </ul>
            </div>

            <p v-if="!shown.length" class="text-[13px] text-muted">{{ t(meta.can.log ? 'projects.time.empty' : 'projects.time.empty_read') }}</p>
            <ul v-else class="space-y-1.5">
                <li v-for="entry in listed" :key="entry.id" class="rounded-xl border border-line px-3 py-2">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <Clock class="size-4 shrink-0 text-faint" aria-hidden="true" />
                        <span class="tabular text-[13.5px] font-semibold">{{ hoursText(entry.minutes) }}</span>
                        <span class="text-[12.5px] text-muted">{{ formatDate(entry.worked_on) }}</span>
                        <span v-if="!compact" class="min-w-0 flex-1 truncate text-[13px]" dir="auto">
                            {{ entry.user.name }} · {{ entry.task?.title ?? t('projects.time.whole_project') }}
                        </span>
                        <span v-else class="flex-1" />
                        <AppBadge v-if="!entry.billable" tone="outline">{{ t('projects.time.not_billable') }}</AppBadge>
                        <AppBadge :tone="entry.billed ? 'brand' : timeTone(entry.status)">{{ entry.billed ? t('projects.time.statuses.billed') : t(`projects.time.statuses.${entry.status}`) }}</AppBadge>
                        <span class="flex gap-1">
                            <AppButton v-if="entry.can.approve && compact" size="icon" variant="ghost" :icon="Check" :disabled="busy" :aria-label="t('projects.time.approve')" @click="approve([entry.id])" />
                            <AppButton v-if="entry.can.unlock" size="icon" variant="ghost" :icon="LockOpen" :disabled="busy" :aria-label="t('projects.time.unlock')" @click="asking = { kind: 'unlock', entry, text: '' }" />
                            <AppButton v-if="entry.can.edit" size="icon" variant="ghost" :icon="PenLine" :disabled="busy" :aria-label="t('projects.time.edit')" @click="logging = { entry }" />
                            <AppButton v-if="entry.can.edit" size="icon" variant="ghost" :icon="Trash2" :disabled="busy" :aria-label="t('projects.time.remove')" @click="remove(entry)" />
                        </span>
                    </div>
                    <p v-if="entry.note" class="mt-1 text-[12.5px] text-muted" dir="auto">{{ entry.note }}</p>
                    <p v-if="entry.status === 'returned' && entry.return_note" class="mt-1 text-[12.5px] text-bad" dir="auto">
                        {{ t('projects.time.return_note', { name: entry.decided_by?.name ?? '', note: entry.return_note }) }}
                    </p>
                </li>
            </ul>
            <button v-if="shown.length > listed.length" type="button" class="mt-2 text-[12.5px] text-brand-text underline" @click="showAll = true">
                {{ t('projects.time.show_all', { count: formatNumber(shown.length) }) }}
            </button>
        </template>

        <LogTimeDialog :open="!!logging" :calls="calls" :places="places" :entry="logging?.entry ?? null" :task-id="taskId ?? ''"
            :today="today" :edit-days="meta?.edit_days ?? 7" @close="logging = null" @saved="load" />

        <AppDialog :open="!!asking" :title="asking?.kind === 'unlock' ? t('projects.time.unlock_title') : t('projects.time.return_title')" @close="asking = null">
            <form id="time-answer" class="grid gap-3" novalidate @submit.prevent="answer">
                <p class="text-[13.5px]">{{ asking?.kind === 'unlock' ? t('projects.time.unlock_text') : t('projects.time.return_text') }}</p>
                <AppField v-if="asking" v-slot="{ id }" :label="asking.kind === 'unlock' ? t('projects.time.reason') : t('projects.time.what_to_change')">
                    <input :id="id" v-model="asking.text" class="field-input" maxlength="500" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="asking = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="time-answer" :loading="busy" :disabled="(asking?.text ?? '').trim().length < 3">
                    {{ asking?.kind === 'unlock' ? t('projects.time.unlock') : t('projects.time.return') }}
                </AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!rating" :title="t('projects.time.rate_title')" @close="rating = null">
            <form id="time-rate" class="grid gap-3" novalidate @submit.prevent="saveRate">
                <AppField v-if="rating" v-slot="{ id }" :label="t('projects.time.rate')" :hint="t('projects.time.rate_hint')" optional>
                    <MoneyInput :id="id" v-model="rating.amount" :currency="rate?.currency_code" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="rating = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="time-rate" :loading="busy">{{ t('projects.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!billing" :title="t('projects.time.bill_title')" @close="billing = null">
            <form id="time-bill" class="grid gap-3" novalidate @submit.prevent="bill">
                <p class="text-[13.5px]">
                    {{ t('projects.time.bill_text', { time: hoursText(toBill), amount: formatMoney({ amount: estimate, currency: rate?.currency_code }) }) }}
                </p>
                <AppField v-if="billing" v-slot="{ id }" :label="t('projects.money.issue_date')">
                    <DateInput :id="id" v-model="billing.day" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="billing = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="time-bill" :loading="busy" :disabled="!billing?.day">{{ t('projects.time.bill_button') }}</AppButton>
            </template>
        </AppDialog>
    </section>
</template>
