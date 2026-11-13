<script setup>
import { computed, ref, watch } from 'vue';
import { Send } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { formatDateTime, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * Before "Send": how many people, how many SMS parts, what it costs, how
 * many SMS are left today, and whether quiet hours make it wait. Sending is
 * the confirm button; the server refuses what is not allowed and says why.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    notice: { type: Object, default: null },
});
const emit = defineEmits(['close', 'sent', 'conflict']);

const estimate = ref(null);
const error = ref(null);
const loading = ref(false);
const busy = ref(false);
const sendError = ref('');

watch(() => props.open, async (open) => {
    if (!open || !props.notice) return;
    estimate.value = null;
    error.value = null;
    sendError.value = '';
    loading.value = true;
    try {
        estimate.value = (await props.api.estimate(props.notice.id)).data;
    } catch (caught) {
        error.value = caught;
    } finally {
        loading.value = false;
    }
});

const withSms = computed(() => (props.notice?.channels ?? []).includes('sms'));
const noPhone = computed(() => (withSms.value && estimate.value ? Math.max(0, estimate.value.recipients - estimate.value.sms) : 0));
const parts = computed(() => (estimate.value ? estimate.value.sms * estimate.value.sms_parts_each : 0));
const left = computed(() => estimate.value?.sms_daily?.left ?? null);
const overLimit = computed(() => withSms.value && left.value !== null && parts.value > left.value);
const later = computed(() => !!props.notice?.send_at);

async function confirm() {
    busy.value = true;
    sendError.value = '';
    try {
        const result = await props.api.send(props.notice.id, props.notice.version);
        toast.success(result.message ?? t('notices.send.done'));
        emit('sent', result.data);
    } catch (caught) {
        if (caught.code === 'version_conflict') {
            toast.error(t('notices.conflict'));
            emit('conflict');
        } else {
            // The server's message says what to do next (SMS not set up, daily limit, nobody to reach).
            sendError.value = caught.message;
        }
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="md" :icon="Send" :title="t('notices.estimate.title')" :description="later ? t('notices.estimate.text_later') : t('notices.estimate.text')" @close="emit('close')">
        <SkeletonRows v-if="loading" :rows="4" />
        <p v-else-if="error" class="rounded-lg bg-bad-soft px-3 py-2 text-[13.5px] text-bad" role="alert">{{ error.message }}</p>
        <div v-else-if="estimate" class="space-y-3 text-[13.5px]">
            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                <div class="rounded-lg bg-subtle p-3">
                    <dt class="text-muted">{{ t('notices.estimate.people') }}</dt>
                    <dd class="tabular text-lg font-semibold">{{ formatNumber(estimate.recipients) }}</dd>
                </div>
                <div v-if="(notice.channels ?? []).includes('board')" class="rounded-lg bg-subtle p-3">
                    <dt class="text-muted">{{ t('notices.channel.board') }}</dt>
                    <dd class="tabular text-lg font-semibold">{{ formatNumber(estimate.board) }}</dd>
                </div>
                <div v-if="(notice.channels ?? []).includes('mail')" class="rounded-lg bg-subtle p-3">
                    <dt class="text-muted">{{ t('notices.channel.mail') }}</dt>
                    <dd class="tabular text-lg font-semibold">{{ formatNumber(estimate.mail) }}</dd>
                </div>
                <div v-if="withSms" class="rounded-lg bg-subtle p-3">
                    <dt class="text-muted">{{ t('notices.channel.sms') }}</dt>
                    <dd class="tabular text-lg font-semibold">{{ formatNumber(estimate.sms) }}</dd>
                </div>
            </dl>

            <template v-if="withSms">
                <p>{{ t('notices.estimate.parts', { each: formatNumber(estimate.sms_parts_each), total: formatNumber(parts) }) }}<span v-if="estimate.sms_unicode"> · {{ t('notices.sms.unicode') }}</span></p>
                <p v-if="estimate.sms_cost">{{ t('notices.estimate.cost', { amount: formatMoney({ amount: estimate.sms_cost.amount_minor, currency: estimate.sms_cost.currency }) }) }}</p>
                <p>
                    {{ t('notices.estimate.today', { used: formatNumber(estimate.sms_daily.used), limit: estimate.sms_daily.limit ? formatNumber(estimate.sms_daily.limit) : t('notices.estimate.no_limit') }) }}
                    <span v-if="left !== null"> · {{ t('notices.estimate.left', { left: formatNumber(left) }) }}</span>
                </p>
                <p v-if="noPhone" class="rounded-lg bg-warn-soft px-3 py-2 text-warn" role="status">{{ t('notices.estimate.no_phone', { count: formatNumber(noPhone) }) }}</p>
                <p v-if="overLimit" class="rounded-lg bg-bad-soft px-3 py-2 text-bad" role="alert">{{ t('notices.estimate.over_limit', { left: formatNumber(left) }) }}</p>
                <p v-if="!estimate.sms_enabled" class="rounded-lg bg-bad-soft px-3 py-2 text-bad" role="alert">{{ t('notices.sms.off') }}</p>
                <p v-if="estimate.sms_waits_until" class="rounded-lg bg-warn-soft px-3 py-2 text-warn" role="status">{{ t('notices.estimate.quiet', { time: formatDateTime(estimate.sms_waits_until) }) }}</p>
            </template>
            <p v-if="!estimate.recipients" class="rounded-lg bg-bad-soft px-3 py-2 text-bad" role="alert">{{ t('notices.estimate.nobody') }}</p>
            <p v-if="sendError" class="rounded-lg bg-bad-soft px-3 py-2 text-bad" role="alert">{{ sendError }}</p>
        </div>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :icon="Send" :loading="busy" :disabled="loading || !estimate || !estimate.recipients" @click="confirm">{{ later ? t('notices.estimate.confirm_later') : t('notices.estimate.confirm') }}</AppButton>
        </template>
    </AppDialog>
</template>
