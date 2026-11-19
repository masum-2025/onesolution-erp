<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Ban, Play, TimerOff } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { newOpId } from '@/lib/billing';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';

/**
 * Line stops of a day (non-productive time): which line, why, from when to
 * when, how many minutes. A line that stops now is written without an end
 * and ended with one tap when it runs again; a stop written later has both
 * times. Minutes stood still come off the line's available minutes in
 * efficiency. Written with factory_erp.produce (offline too); a wrong
 * entry is voided with a reason.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const canWrite = computed(() => setup.can('produce'));
const date = ref('');
const state = reactive({ loading: true, error: null, stops: [], lines: [], reasons: [], timezone: 'UTC', date: '' });

async function load() {
    state.loading = true;
    state.error = null;
    try {
        const { data, meta } = await api.downtimes(date.value ? { date: date.value } : {});
        Object.assign(state, { stops: data, lines: meta.lines, reasons: meta.reasons, timezone: meta.timezone, date: meta.date });
        if (!date.value) date.value = meta.date;
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
load();
watch(date, (value, old) => old && value !== old && load());

const lineOf = (id) => state.lines.find((line) => line.id === id);
const reasonOf = (id) => state.reasons.find((reason) => reason.id === id);
const time = (iso) => formatDate(iso, { timeStyle: 'short', timeZone: state.timezone });
const live = computed(() => state.stops.filter((stop) => !stop.voided_at));
const totals = computed(() => {
    const byLine = {};
    for (const stop of live.value) byLine[stop.line_id] = (byLine[stop.line_id] ?? 0) + (stop.minutes ?? 0);
    return Object.entries(byLine).map(([lineId, minutes]) => ({ lineId, minutes })).sort((a, b) => b.minutes - a.minutes);
});
const openStops = computed(() => live.value.filter((stop) => stop.open));

// HH:MM now on the company's clock.
function nowAt() {
    const parts = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: state.timezone }).formatToParts(new Date());
    return `${parts.find((p) => p.type === 'hour').value}:${parts.find((p) => p.type === 'minute').value}`;
}

// Writing a stop.
const writing = ref(false);
const form = reactive({ line_id: '', reason_id: '', started_at: '', ended_at: '', machine_ref: '', note: '' });
const errors = ref({});
const saving = ref(false);
function openForm(lineId = '') {
    Object.assign(form, { line_id: lineId || state.lines.find((line) => line.is_active)?.id || '', reason_id: '', started_at: nowAt(), ended_at: '', machine_ref: '', note: '' });
    errors.value = {};
    writing.value = true;
}
const ready = computed(() => form.line_id && form.reason_id && form.started_at);
async function save() {
    const body = {
        line_id: form.line_id, reason_id: form.reason_id, started_at: form.started_at,
        ...(form.ended_at ? { ended_at: form.ended_at } : {}), ...(state.date ? { worked_on: state.date } : {}),
        ...(form.machine_ref.trim() ? { machine_ref: form.machine_ref.trim() } : {}), ...(form.note.trim() ? { note: form.note.trim() } : {}),
    };
    saving.value = true;
    errors.value = {};
    try {
        if (globalThis.navigator?.onLine === false) {
            await keepOffline(body);
            return;
        }
        await api.createDowntime({ ...body, op_id: newOpId() });
        toast.success(t(form.ended_at ? 'factory_erp.downtime.saved' : 'factory_erp.downtime.started'));
        writing.value = false;
        await load();
    } catch (error) {
        if (error.code === 'network') {
            await keepOffline(body);
            return;
        }
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
async function keepOffline(body) {
    if (!offline.enabled) {
        toast.error(t('factory_erp.output.offline_off'));
        return;
    }
    await enqueueOffline('factory_erp.downtime', 'create', body);
    toast.success(t('factory_erp.output.kept_offline'));
    writing.value = false;
}

// Ending a stop: now, or at a time written.
const ending = ref(null);
const endAt = ref('');
async function end() {
    saving.value = true;
    try {
        await api.endDowntime(ending.value.id, { base_version: ending.value.version, ...(endAt.value ? { ended_at: endAt.value } : {}) });
        toast.success(t('factory_erp.downtime.ended'));
        ending.value = null;
        await load();
    } catch (error) {
        toast.error(error.message);
        if (error.code === 'version_conflict') {
            ending.value = null;
            await load();
        }
    } finally {
        saving.value = false;
    }
}

// Voiding a wrong entry.
const voiding = ref(null);
const reason = ref('');
async function voidStop() {
    saving.value = true;
    try {
        await api.voidDowntime(voiding.value.id, { base_version: voiding.value.version, reason: reason.value.trim() });
        toast.success(t('factory_erp.downtime.voided'));
        voiding.value = null;
        await load();
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.downtime',
    columns: [
        { key: 'line', label: t('factory_erp.downtime.line'), value: (stop) => lineOf(stop.line_id)?.code ?? '—' },
        { key: 'reason', label: t('factory_erp.downtime.reason'), value: (stop) => reasonOf(stop.reason_id)?.name ?? '—' },
        { key: 'started_at', label: t('factory_erp.downtime.from'), value: (stop) => time(stop.started_at) },
        { key: 'ended_at', label: t('factory_erp.downtime.to'), value: (stop) => (stop.ended_at ? time(stop.ended_at) : t('factory_erp.downtime.still_down')) },
        { key: 'minutes', label: t('factory_erp.downtime.minutes'), type: 'number' },
        { key: 'machine_ref', label: t('factory_erp.downtime.machine') },
    ],
    rows: live.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.downtime" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.downtime.title')" :description="t('factory_erp.downtime.text')" width="lg" :export="exported">
        <template #actions>
            <DateInput v-model="date" :aria-label="t('factory_erp.downtime.day')" class="w-40" />
            <AppButton v-if="canWrite" variant="primary" :icon="TimerOff" :disabled="!state.lines.length || !state.reasons.length" @click="openForm()">{{ t('factory_erp.downtime.new') }}</AppButton>
        </template>

        <SkeletonRows v-if="state.loading && !state.stops.length" :rows="5" />
        <ErrorState v-else-if="state.error" :error="state.error" @retry="load" />
        <template v-else>
            <section v-if="openStops.length" class="mb-4 grid gap-3 sm:grid-cols-2" aria-live="polite">
                <div v-for="stop in openStops" :key="stop.id" class="card flex items-center gap-3 border-s-4 border-s-bad p-4">
                    <div class="min-w-0 flex-1">
                        <p class="text-[14px] font-semibold text-fg">{{ t('factory_erp.downtime.down_now', { line: lineOf(stop.line_id)?.code ?? '—' }) }}</p>
                        <p class="text-[12.5px] text-muted">{{ reasonOf(stop.reason_id)?.name }} · {{ t('factory_erp.downtime.since', { time: time(stop.started_at) }) }}</p>
                    </div>
                    <AppButton v-if="canWrite" variant="primary" size="sm" :icon="Play" @click="ending = stop; endAt = ''">{{ t('factory_erp.downtime.end') }}</AppButton>
                </div>
            </section>

            <section v-if="totals.length" class="card mb-4 p-4">
                <h2 class="text-[13px] font-semibold text-fg">{{ t('factory_erp.downtime.per_line') }}</h2>
                <ul class="mt-2 flex flex-wrap gap-2">
                    <li v-for="row in totals" :key="row.lineId" class="rounded-xl bg-subtle px-3 py-1.5 text-[13px]">
                        <span class="font-medium">{{ lineOf(row.lineId)?.code ?? '—' }}</span>
                        <span class="tabular ms-2 text-muted">{{ t('factory_erp.downtime.minutes_n', { n: formatNumber(row.minutes) }) }}</span>
                    </li>
                </ul>
            </section>

            <section v-if="!state.stops.length" class="card">
                <EmptyState :icon="TimerOff" :title="t('factory_erp.downtime.empty_title')" :text="state.reasons.length ? t('factory_erp.downtime.empty_text') : t('factory_erp.downtime.no_reasons')" />
            </section>
            <ul v-else class="card divide-y divide-line">
                <li v-for="stop in state.stops" :key="stop.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 text-[13px]" :class="stop.voided_at ? 'opacity-60' : ''">
                    <span class="grid h-9 min-w-14 place-items-center rounded-xl bg-subtle px-2 font-mono text-[12px] font-bold" dir="ltr">{{ lineOf(stop.line_id)?.code ?? '—' }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-medium text-fg">{{ reasonOf(stop.reason_id)?.name ?? '—' }}<span v-if="stop.machine_ref" class="ms-2 text-muted">· {{ stop.machine_ref }}</span></p>
                        <p class="text-muted">
                            {{ time(stop.started_at) }} – {{ stop.ended_at ? time(stop.ended_at) : t('factory_erp.downtime.still_down') }}
                            <span v-if="stop.note"> · {{ stop.note }}</span>
                            <span v-if="stop.voided_at"> · {{ t('factory_erp.downtime.voided_because', { reason: stop.void_reason }) }}</span>
                        </p>
                    </div>
                    <AppBadge v-if="stop.open" tone="bad" dot>{{ t('factory_erp.downtime.still_down') }}</AppBadge>
                    <span v-else-if="stop.minutes !== null" class="tabular font-semibold">{{ t('factory_erp.downtime.minutes_n', { n: formatNumber(stop.minutes) }) }}</span>
                    <AppButton v-if="canWrite && !stop.voided_at" size="sm" variant="ghost" :icon="Ban" :aria-label="t('factory_erp.cutting.void')" @click="voiding = stop; reason = ''" />
                </li>
            </ul>
        </template>

        <AppDialog :open="writing" :icon="TimerOff" :title="t('factory_erp.downtime.new')" :description="t('factory_erp.downtime.dialog_text')" @close="writing = false">
            <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.line')" :error="errors.line_id?.[0] ?? null">
                    <select :id="id" v-model="form.line_id" class="field-input">
                        <option v-for="line in state.lines.filter((one) => one.is_active)" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.reason')" :error="errors.reason_id?.[0] ?? null">
                    <select :id="id" v-model="form.reason_id" class="field-input">
                        <option value="" disabled>{{ t('factory_erp.downtime.pick_reason') }}</option>
                        <option v-for="one in state.reasons.filter((r) => r.is_active)" :key="one.id" :value="one.id">{{ one.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.from')" :error="errors.started_at?.[0] ?? null">
                    <input :id="id" v-model="form.started_at" type="time" class="field-input" dir="ltr" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.to')" :hint="t('factory_erp.downtime.to_hint')" :error="errors.ended_at?.[0] ?? null">
                    <input :id="id" v-model="form.ended_at" type="time" class="field-input" dir="ltr" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.machine')">
                    <input :id="id" v-model="form.machine_ref" class="field-input" maxlength="60" :placeholder="t('factory_erp.downtime.machine_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.note')">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="writing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="saving" :disabled="!ready" @click="save">{{ form.ended_at ? t('factory_erp.save') : t('factory_erp.downtime.start') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="ending !== null" :icon="Play" :title="t('factory_erp.downtime.end_title', { line: lineOf(ending?.line_id)?.code ?? '' })" :description="t('factory_erp.downtime.end_text')" @close="ending = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.downtime.to')" :hint="t('factory_erp.downtime.end_hint')">
                <input :id="id" v-model="endAt" type="time" class="field-input sm:w-40" dir="ltr" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="ending = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="saving" @click="end">{{ t('factory_erp.downtime.end') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="voiding !== null" tone="bad" confirm :icon="Ban" :title="t('factory_erp.downtime.void_title')" :description="t('factory_erp.downtime.void_text')" @close="voiding = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.steps.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('factory_erp.output.void_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="saving" :disabled="reason.trim().length < 3" @click="voidStop">{{ t('factory_erp.cutting.void') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
