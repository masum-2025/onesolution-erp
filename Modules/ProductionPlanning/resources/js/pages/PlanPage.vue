<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { CalendarClock, CheckCheck, Lock, LockOpen, Pencil, Scissors, XCircle } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, CountInput, DateInput, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { planningApi } from '../api';
import PlanDialog from '../components/PlanDialog.vue';
import { day, firstError, milliToText, statusTone } from '../lib';

/**
 * One plan: its order, line, pieces, minutes, curve, start and end against
 * the ship date; each day's target against what the line really made; and
 * its steps (change, firm, unfirm, split, done, cancel).
 */
const pp = planningApi(currentOrganization().id);
const route = useRoute();
const record = useResource(() => pp.versusActual(route.params.id));
const lookups = useResource(() => pp.lookups());
const plan = computed(() => record.data.value?.data?.plan ?? null);
const days = computed(() => record.data.value?.data?.days ?? []);
const can = computed(() => plan.value?.can ?? {});
const busy = ref(null);

async function step(name, confirm) {
    let body = { base_version: plan.value.version };
    if (confirm) {
        const confirmed = await confirmAction(confirm);
        if (!confirmed) return;
        if (confirmed.reason) body = { ...body, reason: confirmed.reason };
    }
    busy.value = name;
    try {
        await pp.planStep(plan.value.id, name, body);
        toast.success(t(`production_planning.plan.done_${name}`));
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
        record.reload();
    }
}
const firm = () => step('firm');
const unfirm = () => step('unfirm');
const finish = () => step('done', { title: t('production_planning.plan.confirm_done_title'), message: t('production_planning.plan.confirm_done_text'), confirmLabel: t('production_planning.steps.done') });
const cancel = () => step('cancel', { title: t('production_planning.plan.confirm_cancel_title'), message: t('production_planning.plan.confirm_cancel_text'), confirmLabel: t('production_planning.steps.cancel'), reason: 'required', danger: true });

const editing = ref(false);
function saved() {
    editing.value = false;
    record.reload();
}

// Split: the pieces this plan keeps; the rest goes to a line from a day.
const splitting = ref(false);
const split = reactive({ quantity: 1, line_id: '', earliest_on: '' });
const splitErrors = ref({});
function openSplit() {
    Object.assign(split, { quantity: Math.max(1, Math.floor(plan.value.quantity / 2)), line_id: plan.value.line_id, earliest_on: plan.value.earliest_on });
    splitErrors.value = {};
    splitting.value = true;
}
async function saveSplit() {
    busy.value = 'split';
    splitErrors.value = {};
    try {
        await pp.planStep(plan.value.id, 'split', { base_version: plan.value.version, quantity: split.quantity, line_id: split.line_id, earliest_on: split.earliest_on });
        toast.success(t('production_planning.plan.done_split'));
        splitting.value = false;
        record.reload();
    } catch (error) {
        splitErrors.value = error.errors ?? {};
        if (!Object.keys(splitErrors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const behind = computed(() => {
    const today = lookups.data.value?.data?.today ?? '';
    const past = days.value.filter((row) => row.day <= today);
    const last = past[past.length - 1];
    return last ? last.target_total - last.actual_total : 0;
});

const exported = computed(() => ({
    module: 'production_planning',
    page: 'production_planning.plan',
    title: plan.value ? `${plan.value.number} · ${plan.value.order_number}` : '',
    columns: [
        { key: 'day', label: t('production_planning.fields.day'), type: 'date' },
        { key: 'target', label: t('production_planning.fields.target'), type: 'number' },
        { key: 'actual', label: t('production_planning.fields.actual'), type: 'number' },
        { key: 'target_total', label: t('production_planning.fields.target_total'), type: 'number' },
        { key: 'actual_total', label: t('production_planning.fields.actual_total'), type: 'number' },
    ],
    rows: days.value,
}));
</script>

<template>
    <PageFrame guide="production_planning.guide.plan" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="plan ? `${plan.order_number} · ${plan.style_code}` : t('production_planning.plan.title')" :description="plan ? `${plan.number} · ${plan.line_code} · ${plan.line_name}` : ''" width="lg" :export="exported" :resource="record"
               :not-found="{ icon: CalendarClock, title: t('production_planning.plan.not_found') }">
        <template #eyebrow>
            <RouterLink :to="{ name: 'production-planning-plans' }" class="text-[13px] text-muted hover:underline">{{ t('production_planning.plans.title') }}</RouterLink>
        </template>
        <template v-if="plan" #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton v-if="can.edit" variant="secondary" :icon="Pencil" @click="editing = true">{{ t('production_planning.steps.edit') }}</AppButton>
                <AppButton v-if="can.split" variant="secondary" :icon="Scissors" @click="openSplit">{{ t('production_planning.steps.split') }}</AppButton>
                <AppButton v-if="can.firm" variant="primary" :icon="Lock" :loading="busy === 'firm'" @click="firm">{{ t('production_planning.steps.firm') }}</AppButton>
                <AppButton v-if="can.unfirm" variant="secondary" :icon="LockOpen" :loading="busy === 'unfirm'" @click="unfirm">{{ t('production_planning.steps.unfirm') }}</AppButton>
                <AppButton v-if="can.done" variant="primary" :icon="CheckCheck" :loading="busy === 'done'" @click="finish">{{ t('production_planning.steps.done') }}</AppButton>
                <AppButton v-if="can.cancel" variant="danger" :icon="XCircle" :loading="busy === 'cancel'" @click="cancel">{{ t('production_planning.steps.cancel') }}</AppButton>
            </div>
        </template>

        <template v-if="plan">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap gap-2">
                    <AppBadge :tone="statusTone(plan.status)">{{ t(`production_planning.status.${plan.status}`) }}</AppBadge>
                    <AppBadge v-if="['draft', 'firm'].includes(plan.status)" :tone="statusTone(plan.ship_state)" dot>{{ t(`production_planning.ship_state.${plan.ship_state}`) }}</AppBadge>
                </div>
                <dl class="grid grid-cols-2 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-4">
                    <div><dt class="text-muted">{{ t('production_planning.fields.quantity') }}</dt><dd class="tabular font-medium">{{ plan.quantity }} / {{ plan.order_pieces }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.smv') }}</dt><dd class="tabular font-medium" dir="ltr">{{ milliToText(plan.smv_milli) }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.curve') }}</dt><dd class="font-medium">{{ plan.curve_name ?? t('production_planning.plan.full_speed') }}<span v-if="plan.curve_steps" class="block text-[12px] text-muted" dir="ltr">{{ plan.curve_steps.join(' → ') }}%</span></dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.earliest_on') }}</dt><dd class="font-medium">{{ day(plan.earliest_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.start_on') }}</dt><dd class="font-medium">{{ day(plan.start_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.end_on') }}</dt><dd class="font-medium" :class="plan.ship_state === 'late' ? 'text-bad' : ''">{{ day(plan.end_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.ship_on') }}</dt><dd class="font-medium">{{ day(plan.ship_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('production_planning.fields.sequence') }}</dt><dd class="tabular font-medium">{{ plan.sequence }}</dd></div>
                </dl>
                <p v-if="plan.note" class="mt-3 text-[13px] text-muted">{{ plan.note }}</p>
                <p v-if="plan.cancel_reason" class="mt-3 text-[13px] text-bad">{{ t('production_planning.plan.cancelled_because', { reason: plan.cancel_reason }) }}</p>
                <p v-if="plan.status === 'firm'" class="mt-3 text-[12.5px] text-muted">{{ t('production_planning.plan.firm_note') }}</p>
            </section>

            <section class="card">
                <h2 class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3 text-[14.5px] font-semibold">
                    {{ t('production_planning.plan.days_title') }}
                    <AppBadge v-if="behind > 0" tone="warn">{{ t('production_planning.plan.behind', { count: behind }) }}</AppBadge>
                </h2>
                <p v-if="!days.length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.plan.no_days') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead class="text-muted">
                            <tr>
                                <th class="px-5 py-2 text-start font-medium">{{ t('production_planning.fields.day') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.target') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.actual') }}</th>
                                <th class="px-3 py-2 text-end font-medium">{{ t('production_planning.fields.target_total') }}</th>
                                <th class="px-5 py-2 text-end font-medium">{{ t('production_planning.fields.actual_total') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="row in days" :key="row.day">
                                <td class="px-5 py-2">{{ day(row.day) }}</td>
                                <td class="tabular px-3 py-2 text-end">{{ row.target }}</td>
                                <td class="tabular px-3 py-2 text-end" :class="row.actual < row.target && row.actual > 0 ? 'text-warn' : ''">{{ row.actual }}</td>
                                <td class="tabular px-3 py-2 text-end">{{ row.target_total }}</td>
                                <td class="tabular px-5 py-2 text-end">{{ row.actual_total }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <PlanDialog :open="editing" :api="pp" :look="lookups.data.value?.data ?? null" :plan="plan" @close="editing = false" @saved="saved" />
        <AppDialog :open="splitting" :title="t('production_planning.plan.split_title')" :description="t('production_planning.plan.split_text')" :icon="CalendarClock" @close="splitting = false">
            <form id="production-planning-split" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveSplit">
                <AppField v-slot="{ id }" :label="t('production_planning.plan.keep')" :error="firstError(splitErrors, 'quantity')" :hint="t('production_planning.plan.rest', { count: Math.max(0, (plan?.quantity ?? 0) - split.quantity) })">
                    <CountInput :id="id" v-model="split.quantity" :min="1" :max="Math.max(1, (plan?.quantity ?? 2) - 1)" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.plan.rest_line')" :error="firstError(splitErrors, 'line_id')">
                    <select :id="id" v-model="split.line_id" class="field-input">
                        <option v-for="line in lookups.data.value?.data?.lines ?? []" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.earliest_on')" :error="firstError(splitErrors, 'earliest_on')" class="sm:col-span-2">
                    <DateInput :id="id" v-model="split.earliest_on" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="splitting = false">{{ t('production_planning.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="production-planning-split" :loading="busy === 'split'">{{ t('production_planning.steps.split') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
