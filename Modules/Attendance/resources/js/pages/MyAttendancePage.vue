<script setup>
import { computed, ref, watch } from 'vue';
import { ChevronLeft, ChevronRight, CloudOff, Fingerprint, LogIn, LogOut, MapPin, PenLine, UserX } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { enqueueOffline, keepOfflineRecord, offline, offlineRecords } from '@/lib/offline';
import { t } from '@/lib/i18n';
import { attendanceApi } from '../api';
import { dayTimes, dayTone, durationParts, nextPunch, shiftMonth } from '../lib';
import { findPosition } from '../location';
import CorrectionDialog from '../components/CorrectionDialog.vue';
import TimerPanel from '../components/TimerPanel.vue';

/**
 * An employee's own attendance: one big button to check in or out, today
 * as the server works it out, the days of a month, and asking to fix one.
 * Where the unit asks for it the phone's location goes with the tap (only
 * then); without a network the tap is kept on the phone (Offline mode) and
 * sent when it is back. Where the unit uses the timer (ATT-4) the button is
 * the timer, also without a network.
 */
const org = currentOrganization();
const attendance = attendanceApi(org.id);

const me = useResource(() => attendance.me());
const data = computed(() => me.data.value?.data ?? null);
const today = computed(() => data.value?.today ?? null);
const action = computed(() => nextPunch(today.value));

/** The timer as the server has it, or without a network as this phone last saw it. */
const timer = useResource(async () => {
    try {
        const { data: state } = await attendance.myTimer();
        const view = { ...state, id: 'me', offset: Date.parse(state.server_now) - Date.now() };
        await keepOfflineRecord('attendance.timer_view', view).catch(() => null);
        return view;
    } catch (error) {
        if (error.code !== 'network') throw error;
        const kept = (await offlineRecords('attendance.timer_view').catch(() => []))[0];
        if (!kept) throw error;
        return kept;
    }
});
const timing = computed(() => Boolean(timer.data.value?.enabled || timer.data.value?.current));
const loading = computed(() => (me.loading.value && !data.value) || (timer.loading.value && !timer.data.value));
const failure = computed(() => (timing.value && me.error.value?.code === 'network' ? null : me.error.value ?? (timer.data.value ? null : timer.error.value)));

const month = ref(new Date().toISOString().slice(0, 7));
const days = useResource(() => attendance.myDays(month.value));
const corrections = useResource(() => attendance.myCorrections());
const punching = ref(false);
const asking = ref(null);

const time = (iso) => (iso ? formatDate(iso, { timeStyle: 'short' }) : '—');
const duration = (minutes) => t('attendance.duration', durationParts(minutes));

const locating = ref(false);

/** Where the phone is (asked only when the unit needs it); null when the person said no. */
async function locate() {
    locating.value = true;
    try {
        return await findPosition();
    } finally {
        locating.value = false;
    }
}

const reload = () => Promise.all([me.reload(), timer.reload(), days.reload()]);

// Taps kept on the phone were sent: show what the server made of them.
watch(() => offline.pending, (now, before) => {
    if (now < before) reload();
});

async function keepOffline(fix) {
    if (!offline.enabled) {
        toast.error(t('attendance.me.offline_off'));
        return;
    }
    await enqueueOffline('attendance.punch', 'create', fix ?? {});
    toast.success(t('attendance.me.kept_offline'));
}

async function punch() {
    punching.value = true;
    try {
        const fix = data.value.location_required ? await locate() : null;
        if (data.value.location_required && !fix) {
            toast.error(t('attendance.me.location_denied'));
            return;
        }
        if (globalThis.navigator?.onLine === false) {
            await keepOffline(fix);
            return;
        }
        const opId = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random()}`;
        const { data: result } = await attendance.punch({ op_id: opId, ...(fix ?? {}) });
        // A second tap within a minute is the punch already made: say so, rather than "checked out".
        if (result.repeated) toast.info(t('attendance.me.already_punched', { time: time(result.punch.punched_at) }));
        else toast.success(t(action.value === 'in' ? 'attendance.me.checked_in' : 'attendance.me.checked_out', { time: time(result.punch.punched_at) }));
        await Promise.all([me.reload(), days.reload()]);
    } catch (error) {
        if (error.code === 'network') await keepOffline(null);
        else toast.error(error.message);
    } finally {
        punching.value = false;
    }
}

function moveMonth(by) {
    month.value = shiftMonth(month.value, by);
    days.reload();
}

function sent() {
    asking.value = null;
    corrections.reload();
}
</script>

<template>
    <PageFrame guide="attendance.guide.me" :title="t('attendance.me.title')" :description="t('attendance.me.text')" width="full">
        <template v-if="data" #actions>
            <AppButton variant="secondary" :icon="PenLine" @click="asking = new Date().toISOString().slice(0, 10)">{{ t('attendance.me.ask') }}</AppButton>
        </template>

        <section v-if="loading" class="card"><SkeletonRows :rows="4" /></section>
        <section v-else-if="me.error.value?.code === 'not_linked'" class="card">
            <EmptyState :icon="UserX" :title="t('attendance.me.not_linked')" :text="t('attendance.me.not_linked_text')" />
        </section>
        <section v-else-if="failure" class="card"><ErrorState compact :error="failure" @retry="reload" /></section>

        <div v-else-if="data || timing" class="grid gap-5 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
            <!-- Today -->
            <TimerPanel v-if="timing" :state="timer.data.value" :attendance="attendance" @changed="reload" />
            <section v-else class="card flex flex-col items-center gap-4 p-6 text-center">
                <p class="text-[13px] text-muted">{{ formatDate(new Date().toISOString(), { dateStyle: 'full' }) }}</p>
                <AppBadge v-if="today" :tone="dayTone(today.status)" dot>{{ t(`attendance.status.${today.status}`) }}</AppBadge>
                <button
                    v-if="data.can_punch"
                    type="button"
                    class="grid size-40 place-items-center rounded-full shadow-lg transition focus-visible:outline-4 focus-visible:outline-offset-4 disabled:opacity-60"
                    :class="action === 'in' ? 'bg-brand text-brand-fg hover:bg-brand-hover' : 'bg-fg text-surface hover:opacity-90'"
                    :disabled="punching"
                    @click="punch"
                >
                    <span class="grid justify-items-center gap-1.5">
                        <component :is="punching ? Fingerprint : action === 'in' ? LogIn : LogOut" class="size-9" aria-hidden="true" />
                        <span class="text-[17px] font-semibold">{{ t(action === 'in' ? 'attendance.me.check_in' : 'attendance.me.check_out') }}</span>
                    </span>
                </button>
                <p v-else class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted">{{ t('attendance.me.no_punch') }}</p>
                <p v-if="data.can_punch && data.location_required" class="flex items-center gap-1.5 text-[12.5px] text-muted">
                    <MapPin class="size-4" aria-hidden="true" />{{ locating ? t('attendance.me.locating') : t('attendance.me.location_note') }}
                </p>
                <p v-if="offline.pending" class="flex items-center gap-1.5 rounded-full bg-warn-soft px-3 py-1 text-[12.5px] text-warn" role="status">
                    <CloudOff class="size-4" aria-hidden="true" />{{ t('attendance.me.waiting_to_send', { count: offline.pending }) }}
                </p>

                <dl class="grid w-full grid-cols-3 gap-2 text-[13px]">
                    <div><dt class="text-muted">{{ t('attendance.day.in') }}</dt><dd class="tabular font-semibold">{{ time(today?.first_in_at) }}</dd></div>
                    <div><dt class="text-muted">{{ t('attendance.day.out') }}</dt><dd class="tabular font-semibold">{{ time(today?.last_out_at) }}</dd></div>
                    <div><dt class="text-muted">{{ t('attendance.day.worked') }}</dt><dd class="tabular font-semibold">{{ today?.worked_minutes ? duration(today.worked_minutes) : '—' }}</dd></div>
                </dl>
                <ul v-if="data.punches.length" class="w-full divide-y divide-line rounded-xl border border-line text-start text-[12.5px]">
                    <li v-for="item in data.punches" :key="item.id" class="flex justify-between px-3 py-1.5">
                        <span class="tabular">{{ formatDate(item.punched_at, { dateStyle: 'medium', timeStyle: 'short' }) }}</span>
                        <span class="text-muted">{{ t(`attendance.source.${item.source}`) }}</span>
                    </li>
                </ul>
            </section>

            <div class="grid min-w-0 grid-cols-1 content-start gap-5">
                <!-- My month -->
                <section class="card">
                    <header class="flex items-center justify-between gap-3 border-b border-line px-5 py-3">
                        <h2 class="text-[14.5px] font-semibold">{{ t('attendance.me.month') }}</h2>
                        <div class="flex items-center gap-1">
                            <AppButton size="icon-sm" variant="ghost" :icon="ChevronLeft" :aria-label="t('attendance.common.previous_month')" @click="moveMonth(-1)" />
                            <span class="min-w-28 text-center text-[13px] font-medium">{{ formatDate(`${month}-01T00:00:00Z`, { month: 'long', year: 'numeric', timeZone: 'UTC' }) }}</span>
                            <AppButton size="icon-sm" variant="ghost" :icon="ChevronRight" :aria-label="t('attendance.common.next_month')" @click="moveMonth(1)" />
                        </div>
                    </header>
                    <SkeletonRows v-if="days.loading.value && !days.data.value" :rows="5" />
                    <ErrorState v-else-if="days.error.value" compact :error="days.error.value" @retry="days.reload()" />
                    <p v-else-if="!days.data.value?.data.length" class="px-5 py-6 text-center text-[13px] text-muted">{{ t('attendance.me.no_days') }}</p>
                    <ul v-else class="divide-y divide-line">
                        <li v-for="day in days.data.value.data" :key="day.work_date" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2.5 text-[13px]">
                            <span class="w-28 shrink-0">{{ formatDate(`${day.work_date}T00:00:00Z`, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }) }}</span>
                            <AppBadge :tone="dayTone(day.status)" dot>{{ t(`attendance.status.${day.status}`) }}</AppBadge>
                            <span class="flex-1"></span>
                            <span class="tabular text-muted"><span v-for="(pair, index) in dayTimes(day)" :key="index" class="block">{{ time(pair.in) }} – {{ time(pair.out) }}</span></span>
                            <span v-if="day.late_minutes" class="tabular text-[12px] text-muted">{{ t('attendance.day.late_by', { time: duration(day.late_minutes) }) }}</span>
                            <span v-if="day.early_minutes" class="tabular text-[12px] text-muted">{{ t('attendance.day.early_by', { time: duration(day.early_minutes) }) }}</span>
                        </li>
                    </ul>
                </section>

                <!-- My corrections -->
                <section v-if="corrections.data.value?.data.length" class="card">
                    <header class="border-b border-line px-5 py-3"><h2 class="text-[14.5px] font-semibold">{{ t('attendance.me.corrections') }}</h2></header>
                    <ul class="divide-y divide-line">
                        <li v-for="item in corrections.data.value.data" :key="item.id" class="flex flex-wrap items-center gap-3 px-5 py-2.5 text-[13px]">
                            <span class="w-28 shrink-0">{{ formatDate(`${item.work_date}T00:00:00Z`, { day: 'numeric', month: 'short', timeZone: 'UTC' }) }}</span>
                            <span class="min-w-0 flex-1 truncate text-muted">{{ item.reason }}</span>
                            <AppBadge :tone="item.status === 'approved' ? 'ok' : item.status === 'rejected' ? 'bad' : 'warn'">{{ t(`attendance.correction.status.${item.status}`) }}</AppBadge>
                        </li>
                    </ul>
                </section>
            </div>
        </div>

        <CorrectionDialog :open="asking !== null" :date="asking ?? ''" :send="(body) => attendance.askMine(body)" @close="asking = null" @sent="sent" />
    </PageFrame>
</template>
