<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { CloudOff, LocateFixed, MapPin, Search, Store, TriangleAlert } from 'lucide-vue-next';
import { AppButton, AppField, EmptyState, ErrorState, PageFrame, newOpId, toast } from '@/ui';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dismissOutcome, enqueueOffline, keepOfflineRecord, offline, offlineRecords, offlineWaiting, syncNow } from '@/lib/offline';
import { findPosition } from '@/lib/position';
import { currentOrganization } from '@/lib/session';
import { useResource } from '@/lib/useResource';
import { fieldForceApi } from '../api';
import { OUTCOMES, VISIT_KIND, findOutlets, nearestFirst, visitView, workingNow } from '../lib';
import VisitBadges from '../components/VisitBadges.vue';

/**
 * A sales representative's day: "I am here" at an outlet, then "done" with
 * what came of it. The phone's place is asked only when a button is
 * pressed. Without a network the taps wait on this phone (Offline mode) and
 * go in order; the outlets and today's visits are kept (encrypted) too.
 */
const SHOWN = 50;

const fieldForce = fieldForceApi(currentOrganization().id);

/** From the server, or without a network as this phone last saw it. */
async function remembered(kind, load) {
    try {
        const fresh = { id: 'me', ...(await load()) };
        await keepOfflineRecord(kind, fresh).catch(() => null);
        return fresh;
    } catch (error) {
        if (error.code !== 'network') throw error;
        const kept = (await offlineRecords(kind).catch(() => []))[0];
        if (!kept) throw error;
        return { ...kept, kept: true };
    }
}

const mine = useResource(() => remembered('field_force.my_visits', async () => {
    const { data } = await fieldForce.mine();
    return { ...data, offset: Date.parse(data.server_now) - Date.now() };
}));
const outlets = useResource(() => remembered('field_force.outlets', async () => {
    const { data, meta } = await fieldForce.outlets();
    return { list: data, more: meta.more };
}));
const state = computed(() => mine.data.value);

const waiting = ref([]);
const timerTaps = ref([]);
async function readWaiting() {
    [waiting.value, timerTaps.value] = await Promise.all([VISIT_KIND, 'attendance.timer'].map((kind) => offlineWaiting(kind).catch(() => [])));
}
watch([() => offline.pending, state], readWaiting, { immediate: true });
// Taps kept on the phone were sent: show what the server made of them.
watch(() => offline.pending, (now, before) => now < before && mine.reload());

const now = ref(Date.now());
const tick = setInterval(() => (now.value = Date.now()), 15000);
onBeforeUnmount(() => clearInterval(tick));

const serverTime = (ms) => new Date(ms + (state.value?.offset ?? 0)).toISOString();
const names = computed(() => Object.fromEntries((outlets.data.value?.list ?? []).map((outlet) => [outlet.id, outlet.name])));
const localDay = (iso) => formatDate(iso, { dateStyle: 'short', timeZone: state.value.timezone });
const view = computed(() => {
    // A state kept since another day: only a visit still running matters.
    const old = state.value.kept && localDay(state.value.server_now) !== localDay(serverTime(now.value));
    return visitView({ current: state.value.current, today: old ? [] : state.value.today }, waiting.value, names.value, serverTime);
});
const working = computed(() => workingNow(state.value.working, timerTaps.value));
// Without a network a timer started since is not known here: do not stand in the way then.
const blocked = computed(() => !working.value && (!state.value.kept || timerTaps.value.length > 0));
const orders = computed(() => view.value.today.filter((visit) => visit.outcome === 'order').length);
const minutes = computed(() => (view.value.current ? Math.max(0, Math.floor((Date.parse(serverTime(now.value)) - Date.parse(view.value.current.started_at)) / 60000)) : 0));
const refused = computed(() => offline.outcomes.filter((outcome) => outcome.operation?.kind === VISIT_KIND));
const time = (iso) => (iso ? formatDate(iso, { timeStyle: 'short' }) : '');

// Choosing an outlet.
const search = ref('');
const here = ref(null);
const locating = ref(false);
const found = ref(null);
const choices = computed(() => nearestFirst(found.value ?? findOutlets(outlets.data.value?.list ?? [], search.value), here.value));
const tooMany = computed(() => choices.value.length > SHOWN || (outlets.data.value?.more && !search.value.trim()));

// More outlets than the phone holds: the server searches (the phone's own list without a network).
let searching;
watch(search, (text) => {
    clearTimeout(searching);
    found.value = null;
    if (!outlets.data.value?.more || !text.trim()) return;
    searching = setTimeout(async () => {
        const answer = await fieldForce.outlets(text.trim()).catch(() => null);
        if (answer && search.value === text) found.value = answer.data;
    }, 300);
});
onBeforeUnmount(() => clearTimeout(searching));

async function sortNearest() {
    locating.value = true;
    here.value = await findPosition(15000);
    locating.value = false;
    if (!here.value) toast.error(t('field_force.me.no_location'));
}

const busy = ref(null);
const outcome = ref('');
const note = ref('');

async function keep(data, opId) {
    if (!offline.enabled) {
        toast.error(t('field_force.me.offline_off'));
        return false;
    }
    try {
        await enqueueOffline(VISIT_KIND, 'create', data, null, null, opId);
        await readWaiting();
        toast.success(t('field_force.me.kept'));
        return true;
    } catch (error) {
        toast.error(t(error.code === 'lease_expired' ? 'field_force.me.lease_expired' : 'field_force.me.not_kept'));
        return false;
    }
}

/** Sends a tap, or keeps it behind the ones (timer taps too) still waiting. True when it counted. */
async function send(data, opId, request) {
    const queued = () => waiting.value.length + timerTaps.value.length;
    const online = globalThis.navigator?.onLine !== false;
    await readWaiting();
    if (online && queued()) {
        await syncNow().catch(() => null);
        await readWaiting();
    }
    if (!online || queued()) return keep(data, opId);
    try {
        await request();
        return true;
    } catch (error) {
        if (error.code === 'network') return keep(data, opId);
        toast.error(error.message);
        return false;
    } finally {
        await mine.reload();
    }
}

async function start(outlet) {
    if (busy.value) return;
    busy.value = outlet.id;
    try {
        const fix = await findPosition(state.value.location_required ? 20000 : 10000);
        if (!fix && state.value.location_required && outlet.latitude_micro !== null) {
            toast.error(t('field_force.me.no_location'));
            return;
        }
        if (fix) here.value = fix;
        const opId = newOpId();
        const body = { dealer_id: outlet.id, ...(fix ?? {}) };
        if (await send({ step: 'start', ...body }, opId, () => fieldForce.start({ op_id: opId, ...body }))) search.value = '';
    } finally {
        busy.value = null;
    }
}

async function finish() {
    const visit = view.value.current;
    if (busy.value || !visit || !outcome.value) return;
    busy.value = 'finish';
    try {
        const opId = newOpId();
        const body = { outcome: outcome.value, note: note.value.trim() || null };
        // A visit the server has not told us about yet has no id: its answer comes with the sync.
        const request = () => {
            const id = visit.id ?? (state.value.current?.op_id === visit.op_id ? state.value.current.id : null);
            if (!id) throw Object.assign(new Error(t('field_force.me.try_again')), { code: 'unknown_visit' });
            return fieldForce.finish(id, { op_id: opId, ...body });
        };
        if (!visit.id && globalThis.navigator?.onLine !== false) {
            await syncNow().catch(() => null);
            await mine.reload();
        }
        if (await send({ step: 'finish', visit_op_id: visit.op_id, ...body }, opId, request)) {
            outcome.value = '';
            note.value = '';
        }
    } finally {
        busy.value = null;
    }
}

async function seen() {
    for (const item of refused.value) await dismissOutcome(item.operation.op_id);
}
</script>

<template>
    <PageFrame guide="field_force.guide.me" :title="t('field_force.me.title')" :description="t('field_force.me.text')" width="lg" :resource="mine">
        <div v-if="state" class="flex flex-col gap-5">
            <dl class="grid grid-cols-2 gap-3">
                <div class="card p-4"><dt class="text-[13px] text-muted">{{ t('field_force.me.visits') }}</dt><dd class="tabular text-[28px] font-semibold leading-tight">{{ formatNumber(view.today.length) }}</dd></div>
                <div class="card p-4"><dt class="text-[13px] text-muted">{{ t('field_force.me.orders') }}</dt><dd class="tabular text-[28px] font-semibold leading-tight">{{ formatNumber(orders) }}</dd></div>
            </dl>

            <p v-if="waiting.length" class="flex items-center gap-2 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn" role="status">
                <CloudOff class="size-4 shrink-0" aria-hidden="true" />{{ t('field_force.me.waiting', { count: formatNumber(waiting.length) }) }}
            </p>
            <div v-if="refused.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn" role="alert">
                <p>{{ t('field_force.me.refused', { count: formatNumber(refused.length) }) }}</p>
                <AppButton class="mt-2" size="sm" variant="secondary" @click="seen">{{ t('field_force.me.seen') }}</AppButton>
            </div>

            <section v-if="view.current" class="card border-brand p-5" aria-live="polite">
                <p class="text-[13px] text-muted">{{ t('field_force.me.running', { time: time(view.current.started_at), minutes: formatNumber(minutes) }) }}</p>
                <h2 class="mt-1 text-[20px] font-semibold">{{ view.current.dealer_name ?? t('field_force.me.outlet') }}</h2>
                <p v-if="view.current.distance_m !== null && view.current.distance_m !== undefined" class="text-[13px] text-muted">{{ t('field_force.me.metres', { metres: formatNumber(view.current.distance_m) }) }}</p>

                <fieldset class="mt-4">
                    <legend class="mb-2 text-[13.5px] font-medium">{{ t('field_force.me.result') }}</legend>
                    <div class="grid grid-cols-3 gap-2">
                        <label v-for="value in OUTCOMES" :key="value" class="flex min-h-12 cursor-pointer items-center justify-center rounded-xl border px-2 py-2 text-center text-[13.5px] font-medium focus-within:ring-2 focus-within:ring-brand" :class="outcome === value ? 'border-brand bg-brand-soft text-brand' : 'border-line'">
                            <input v-model="outcome" type="radio" name="outcome" class="sr-only" :value="value" />{{ t(`field_force.outcome.${value}`) }}
                        </label>
                    </div>
                </fieldset>
                <AppField v-slot="{ id }" class="mt-4" :label="t('field_force.me.note')"><textarea :id="id" v-model="note" rows="2" class="field-input" maxlength="300"></textarea></AppField>
                <AppButton class="mt-4 w-full" variant="primary" size="lg" :disabled="!outcome" :loading="busy === 'finish'" @click="finish">{{ t('field_force.me.finish') }}</AppButton>
            </section>

            <section v-else-if="blocked" class="card flex flex-col items-start gap-3 p-5">
                <p class="flex items-start gap-2 text-[14px]"><TriangleAlert class="mt-0.5 size-4 shrink-0 text-warn" aria-hidden="true" />{{ t('field_force.me.not_working') }}</p>
                <AppButton variant="primary" :to="{ name: 'attendance-me' }">{{ t('field_force.me.open_timer') }}</AppButton>
            </section>

            <section v-else class="card">
                <div class="flex flex-wrap items-center gap-2 p-4">
                    <div class="relative min-w-0 flex-1 basis-48">
                        <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                        <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('field_force.me.search')" :aria-label="t('field_force.me.search')" />
                    </div>
                    <AppButton variant="secondary" :icon="LocateFixed" :loading="locating" @click="sortNearest">{{ t('field_force.me.nearest') }}</AppButton>
                </div>
                <ErrorState v-if="outlets.error.value && !outlets.data.value" compact :error="outlets.error.value" @retry="outlets.reload()" />
                <EmptyState v-else-if="outlets.data.value && !choices.length" compact :icon="Store" :title="t(search.trim() ? 'field_force.me.none_found' : 'field_force.me.no_outlets')" :text="search.trim() ? '' : t('field_force.me.no_outlets_text')" />
                <ul v-else class="divide-y divide-line border-t border-line">
                    <li v-for="outlet in choices.slice(0, SHOWN)" :key="outlet.id" class="flex items-center gap-3 px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-[14px] font-medium">{{ outlet.name }}</p>
                            <p class="truncate text-[12.5px] text-muted">
                                {{ outlet.number }}<template v-if="outlet.metres !== null"> · {{ t('field_force.me.metres', { metres: formatNumber(outlet.metres) }) }}</template>
                                <template v-else-if="outlet.latitude_micro === null"> · {{ t('field_force.me.no_point') }}</template>
                            </p>
                        </div>
                        <AppButton variant="primary" :loading="busy === outlet.id" :disabled="busy !== null" @click="start(outlet)">{{ t('field_force.me.start') }}</AppButton>
                    </li>
                </ul>
                <p v-if="tooMany" class="border-t border-line px-4 py-3 text-[12.5px] text-muted">{{ t('field_force.me.more') }}</p>
                <p class="flex items-start gap-1.5 border-t border-line px-4 py-3 text-[12.5px] text-muted"><MapPin class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ t('field_force.me.privacy') }}</p>
            </section>

            <section v-if="view.today.length" class="card">
                <h2 class="px-4 pt-4 text-[14px] font-semibold">{{ t('field_force.me.today') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="visit in view.today" :key="visit.op_id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
                        <div class="min-w-0 flex-1 basis-40">
                            <p class="truncate text-[14px] font-medium">{{ visit.dealer_name ?? t('field_force.me.outlet') }}</p>
                            <p class="tabular text-[12.5px] text-muted">{{ time(visit.started_at) }}<template v-if="visit.ended_at"> – {{ time(visit.ended_at) }}</template></p>
                            <p v-if="visit.note" class="text-[12.5px] text-muted">“{{ visit.note }}”</p>
                        </div>
                        <VisitBadges :visit="visit" />
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
