<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { CloudOff, Coffee, MapPin, Play, Square, TriangleAlert } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dismissOutcome, enqueueOffline, offline, offlineWaiting, syncNow } from '@/lib/offline';
import { toast } from '@/lib/toast';
import { durationParts, timerTone, timerView } from '../lib';
import { findPosition } from '../location';
import TimerRows from './TimerRows.vue';

/**
 * A person's own timer: the running clock and start, break, resume, end. The
 * server keeps the time; this shows its state plus the taps still waiting on
 * this phone. Taps are sent in order: while some wait, a new one joins them.
 */
const KIND = 'attendance.timer';

const props = defineProps({
    // GET me/timer, with offset: the server's clock less this phone's (ms).
    state: { type: Object, required: true },
    attendance: { type: Object, required: true },
});
const emit = defineEmits(['changed']);

const now = ref(Date.now());
const tick = setInterval(() => (now.value = Date.now()), 1000);
onBeforeUnmount(() => clearInterval(tick));

const waiting = ref([]);
const readWaiting = async () => (waiting.value = await offlineWaiting(KIND).catch(() => []));
watch([() => offline.pending, () => props.state], readWaiting, { immediate: true });

const serverTime = (ms) => new Date(ms + props.state.offset).toISOString();
const taps = computed(() => waiting.value.map((operation) => ({ step: operation.data.step, at: serverTime(Date.parse(operation.made_at)) })));
const view = computed(() => timerView(props.state, taps.value, serverTime(now.value)));
const status = computed(() => view.value.current?.status ?? 'idle');
const refused = computed(() => offline.outcomes.filter((outcome) => outcome.operation?.kind === KIND));

const two = (value) => formatNumber(value, { minimumIntegerDigits: 2, useGrouping: false });
const clock = computed(() => [view.value.seconds / 3600, (view.value.seconds / 60) % 60, view.value.seconds % 60].map((value) => two(Math.floor(value))).join(':'));
const duration = (minutes) => t('attendance.duration', durationParts(minutes));
const worked = computed(() => Math.floor(view.value.total / 60));
const share = computed(() => Math.min(100, Math.round((worked.value / Math.max(1, props.state.full_day_minutes)) * 100)));

const busy = ref(null);

async function keep(step, fix, opId) {
    if (!offline.enabled) {
        toast.error(t('attendance.me.offline_off'));
        return;
    }
    try {
        await enqueueOffline(KIND, 'create', { step, ...(fix ?? {}) }, null, null, opId);
        await readWaiting();
        toast.success(t('attendance.timer.kept'));
    } catch (error) {
        toast.error(t(error.code === 'lease_expired' ? 'attendance.timer.lease_expired' : 'attendance.timer.not_kept'));
    }
}

async function tap(step) {
    if (busy.value) return;
    if (step === 'out' && !(await confirmAction({ title: t('attendance.timer.out_title'), message: t('attendance.timer.out_text'), confirmLabel: t('attendance.timer.out') }))) return;

    busy.value = step;
    let fix = null;
    const opId = newOpId();
    try {
        const placed = ['in', 'out'].includes(step);
        if (placed && (props.state.location_required || props.state.location_recorded)) {
            fix = await findPosition(props.state.location_required ? 20000 : 8000);
            if (!fix && props.state.location_required) {
                toast.error(t('attendance.me.location_denied'));
                return;
            }
        }
        const online = globalThis.navigator?.onLine !== false;
        if (online && (await readWaiting()).length) {
            await syncNow().catch(() => null);
            await readWaiting();
        }
        if (!online || waiting.value.length) {
            await keep(step, fix, opId);
            return;
        }
        await props.attendance.tapTimer(step, { op_id: opId, ...(fix ?? {}) });
        toast.success(t(`attendance.timer.done_${step}`));
        emit('changed');
    } catch (error) {
        if (error.code === 'network') {
            await keep(step, fix, opId);
            return;
        }
        toast.error(error.message);
        // Another phone, or the server, changed the timer meanwhile.
        emit('changed');
    } finally {
        busy.value = null;
    }
}

async function seen() {
    for (const outcome of refused.value) await dismissOutcome(outcome.operation.op_id);
}
</script>

<template>
    <section class="card flex flex-col items-center gap-4 self-start p-6 text-center">
        <p class="text-[13px] text-muted">{{ formatDate(serverTime(now), { dateStyle: 'full' }) }}</p>
        <AppBadge :tone="timerTone(status)" dot>{{ t(`attendance.timer.status.${status}`) }}</AppBadge>
        <p class="tabular text-[44px] font-semibold leading-none" :class="status === 'running' ? '' : 'text-muted'" dir="ltr" role="timer">{{ clock }}</p>

        <div class="w-full">
            <p class="tabular text-[13px]">{{ t('attendance.timer.today', { done: duration(worked), full: duration(state.full_day_minutes) }) }}</p>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-subtle" aria-hidden="true"><div class="h-full rounded-full bg-brand" :style="{ inlineSize: `${share}%` }"></div></div>
        </div>

        <!-- Ending stays possible for a running timer; starting needs the timer on and the permission. -->
        <div v-if="state.can_punch" class="grid w-full gap-2" :class="view.current ? 'grid-cols-2' : ''">
            <AppButton v-if="!view.current && state.enabled" variant="primary" size="lg" :icon="Play" :loading="busy === 'in'" @click="tap('in')">{{ t('attendance.timer.in') }}</AppButton>
            <template v-if="view.current">
                <AppButton v-if="status === 'running'" variant="secondary" size="lg" :icon="Coffee" :loading="busy === 'break'" :disabled="busy !== null" @click="tap('break')">{{ t('attendance.timer.break') }}</AppButton>
                <AppButton v-else variant="primary" size="lg" :icon="Play" :loading="busy === 'resume'" :disabled="busy !== null" @click="tap('resume')">{{ t('attendance.timer.resume') }}</AppButton>
                <AppButton variant="danger" size="lg" :icon="Square" :loading="busy === 'out'" :disabled="busy !== null" @click="tap('out')">{{ t('attendance.timer.out') }}</AppButton>
            </template>
        </div>
        <p v-else class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted">{{ t('attendance.me.no_punch') }}</p>

        <p v-if="state.can_punch && (state.location_required || state.location_recorded)" class="flex items-start gap-1.5 text-start text-[12.5px] text-muted">
            <MapPin class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ t(state.location_required ? 'attendance.timer.location_required' : 'attendance.timer.location_noted') }}
        </p>
        <p v-if="waiting.length" class="flex items-center gap-1.5 rounded-full bg-warn-soft px-3 py-1 text-[12.5px] text-warn" role="status">
            <CloudOff class="size-4" aria-hidden="true" />{{ t('attendance.me.waiting_to_send', { count: formatNumber(waiting.length) }) }}
        </p>
        <div v-if="refused.length" class="w-full rounded-xl bg-warn-soft px-4 py-3 text-start text-[13px] text-warn" role="alert">
            <p>{{ t('attendance.timer.refused') }}</p>
            <AppButton class="mt-2" size="sm" variant="secondary" @click="seen">{{ t('attendance.timer.seen') }}</AppButton>
        </div>
        <p v-for="item in state.stopped ?? []" :key="item.id" class="flex w-full items-start gap-2 rounded-xl bg-warn-soft px-4 py-3 text-start text-[13px] text-warn">
            <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />{{ t('attendance.timer.stopped', { time: formatDate(item.started_at, { dateStyle: 'medium', timeStyle: 'short' }) }) }}
        </p>

        <div v-if="view.today.length" class="w-full">
            <h2 class="mb-2 text-start text-[13.5px] font-semibold">{{ t('attendance.timer.list') }}</h2>
            <TimerRows :timers="view.today" />
        </div>
    </section>
</template>
