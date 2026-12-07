<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Check, MapPin, X } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { localDateTime, microToDecimal } from '../lib';

/**
 * Settling one timer: its taps (with the place, for people who review), when
 * the work really ended and the break, and why. Approving counts the time,
 * rejecting counts none of it.
 */
const props = defineProps({
    timer: { type: Object, default: null },
    attendance: { type: Object, required: true },
    // The company's timezone: the end is given in it.
    zone: { type: String, default: undefined },
});
const emit = defineEmits(['close', 'done']);

const form = reactive({ ended_at: '', break_minutes: 0, reason: '' });
const errors = ref({});
const busy = ref(null);
// What the fields started with: only changed times are sent, so seconds are not lost.
let before = {};

watch(() => props.timer, (timer) => {
    if (!timer) return;
    // A timer that stopped by itself: nobody knows the end yet.
    before = { ended_at: timer.status === 'held' ? '' : localDateTime(props.zone, new Date(timer.ended_at)), break_minutes: Math.floor(timer.break_seconds / 60) };
    Object.assign(form, before, { reason: '' });
    errors.value = {};
}, { immediate: true });

const ready = computed(() => form.reason.trim().length >= 3);
const fieldError = (name) => errors.value[name]?.[0] ?? null;
const time = (iso) => formatDate(iso, { dateStyle: 'short', timeStyle: 'short', ...(props.zone ? { timeZone: props.zone } : {}) });
const mapLink = (mark) => {
    const [lat, lon] = [microToDecimal(mark.latitude_micro), microToDecimal(mark.longitude_micro)];
    return `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lon}#map=17/${lat}/${lon}`;
};

async function settle(action) {
    if (action === 'reject' && !(await confirmAction({ title: t('attendance.timers.reject_title'), message: t('attendance.timers.reject_text'), confirmLabel: t('attendance.timers.reject'), danger: true }))) return;
    busy.value = action;
    errors.value = {};
    try {
        await props.attendance.reviewTimer(props.timer.id, {
            base_version: props.timer.version,
            action,
            reason: form.reason.trim(),
            ...(action === 'approve' && form.ended_at && form.ended_at !== before.ended_at ? { ended_at: form.ended_at } : {}),
            ...(action === 'approve' && form.break_minutes !== before.break_minutes ? { break_minutes: Number(form.break_minutes) || 0 } : {}),
        });
        toast.success(t(action === 'approve' ? 'attendance.timers.approved' : 'attendance.timers.rejected'));
        emit('done');
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
        if (['version_conflict', 'timer_rejected', 'timer_not_found'].includes(error.code)) emit('done');
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <AppDialog :open="timer !== null" :title="timer ? t('attendance.timers.review_of', { name: timer.employee_name ?? '' }) : t('attendance.timers.review')" @close="emit('close')">
        <form v-if="timer" id="attendance-timer" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="settle('approve')">
            <ul class="divide-y divide-line rounded-xl border border-line text-[13px] sm:col-span-2">
                <li v-for="(mark, index) in timer.marks" :key="index" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
                    <span class="w-20 shrink-0 font-medium">{{ t(`attendance.timers.step.${mark.step}`) }}</span>
                    <span class="tabular">{{ time(mark.marked_at) }}</span>
                    <span class="flex-1 text-[12px] text-muted">
                        <template v-if="mark.source === 'offline'">{{ t('attendance.timers.offline') }}</template>
                        <template v-if="mark.place_name"> · {{ t('attendance.timers.at_place', { place: mark.place_name, metres: formatNumber(mark.distance_m) }) }}</template>
                        <template v-else-if="mark.distance_m !== null"> · {{ t('attendance.timers.distance', { metres: formatNumber(mark.distance_m) }) }}</template>
                        <template v-else-if="mark.accuracy_m !== null"> · {{ t('attendance.timers.accuracy', { metres: formatNumber(mark.accuracy_m) }) }}</template>
                    </span>
                    <a v-if="(mark.latitude_micro ?? null) !== null" :href="mapLink(mark)" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-brand-text underline">
                        <MapPin class="size-3.5" aria-hidden="true" />{{ t('attendance.timers.map') }}
                    </a>
                </li>
            </ul>
            <AppField v-slot="{ id }" :label="t('attendance.timers.ended')" :error="fieldError('ended_at')">
                <input :id="id" v-model="form.ended_at" type="datetime-local" class="field-input" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('attendance.timers.break')" :error="fieldError('break_minutes')">
                <input :id="id" v-model.number="form.break_minutes" type="number" min="0" max="1440" class="field-input tabular text-end" />
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('attendance.timers.reason')" :hint="t('attendance.timers.reason_hint')" :error="fieldError('reason')">
                <input :id="id" v-model="form.reason" class="field-input" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('attendance.common.cancel') }}</AppButton>
            <AppButton variant="secondary" :icon="X" :loading="busy === 'reject'" :disabled="!ready || busy !== null" @click="settle('reject')">{{ t('attendance.timers.reject') }}</AppButton>
            <AppButton variant="primary" type="submit" form="attendance-timer" :icon="Check" :loading="busy === 'approve'" :disabled="!ready || !form.ended_at || busy !== null">{{ t('attendance.timers.approve') }}</AppButton>
        </template>
    </AppDialog>
</template>
