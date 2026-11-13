<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Ban, Check, FileX, PenLine, Send, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDateTime, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { noticesApi } from '../api';
import { STATUS_TONES, canCancel, canEdit } from '../lib';
import EstimateDialog from '../components/EstimateDialog.vue';

/**
 * One notice: its words, who it goes to, the counts, and who has read and
 * acknowledged it. A draft can be edited, sent or deleted; a scheduled one
 * cancelled. Sending shows the estimate first.
 */
const route = useRoute();
const router = useRouter();
const api = noticesApi(currentOrganization().id);
const record = useResource(() => api.show(route.params.id));
const notice = computed(() => record.data.value?.data ?? null);
const canSend = computed(() => can('notices.send'));

const state = ref('');
const page = ref(1);
const recipients = useResource(() => api.recipients(route.params.id, { state: state.value, page: page.value, per_page: 50 }), { immediate: false });
watch(notice, (found) => { if (found && found.status !== 'draft') recipients.reload(); }, { immediate: true });
watch(state, () => { page.value = 1; recipients.reload(); });
const rows = computed(() => recipients.data.value?.data ?? []);
const meta = computed(() => recipients.data.value?.meta ?? { current_page: 1, last_page: 1, total: 0 });
const go = (next) => { page.value = next; recipients.reload(); };
const filters = computed(() => ['', 'unread', 'read', ...(notice.value?.requires_ack ? ['not_acknowledged', 'acknowledged'] : [])].map((value) => ({ value, label: t(`notices.recipients.${value || 'all'}`) })));

const estimating = ref(false);
const busy = ref('');
async function refresh() {
    estimating.value = false;
    await record.reload();
    if (notice.value?.status !== 'draft') await recipients.reload();
}
async function run(kind, call, done) {
    busy.value = kind;
    try {
        await call();
        toast.success(done);
        return true;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('notices.conflict') : error.message);
        if (error.code === 'version_conflict') await refresh();
        return false;
    } finally {
        busy.value = '';
    }
}
async function cancel() {
    const yes = await confirmAction({ title: t('notices.cancel.title'), message: t('notices.cancel.text'), confirmLabel: t('notices.cancel.confirm'), danger: true });
    if (yes && await run('cancel', () => api.cancel(notice.value.id, notice.value.version), t('notices.cancel.done'))) await refresh();
}
async function remove() {
    const yes = await confirmAction({ title: t('notices.remove.title'), message: t('notices.remove.text'), confirmLabel: t('notices.remove.confirm'), danger: true });
    if (yes && await run('remove', () => api.remove(notice.value.id, notice.value.version), t('notices.remove.done'))) router.push({ name: 'notices-sent' });
}

const number = (value) => formatNumber(value ?? 0);
const audienceLines = computed(() => {
    const audience = notice.value?.audience ?? {};
    return [
        audience.staff ? t(audience.staff.role_ids?.length ? 'notices.audience.line_roles' : 'notices.audience.line_staff', { count: number(audience.staff.role_ids?.length) }) : null,
        audience.people?.length ? t('notices.audience.line_people', { count: number(audience.people.length) }) : null,
        audience.education ? t('notices.audience.line_education', { who: t(`notices.audience.who.${audience.education.who}`) }) : null,
    ].filter(Boolean);
});
const exported = computed(() => ({
    module: 'notices',
    page: 'notices.recipients',
    columns: [{ key: 'name', label: t('notices.recipients.name') }, { key: 'about', label: t('notices.recipients.about') }, { key: 'read', label: t('notices.counts.read') }, { key: 'ack', label: t('notices.counts.acknowledged') }],
    rows: rows.value.map((row) => ({ name: row.name, about: row.about?.name ?? '', read: row.read_at ? formatDateTime(row.read_at) : '', ack: row.acknowledged_at ? formatDateTime(row.acknowledged_at) : '' })),
}));
</script>

<template>
    <PageFrame
        guide="notices.guide.notice"
        :title="notice ? textIn(notice.title) : ''"
        :resource="record"
        :not-found="{ icon: FileX, title: t('notices.not_found') }"
        :export="notice && notice.status !== 'draft' ? exported : null"
        width="lg"
    >
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" :to="{ name: 'notices-sent' }">{{ t('notices.back') }}</AppButton>
        </template>
        <template #actions>
            <template v-if="notice && canSend">
                <AppButton v-if="canEdit(notice)" :icon="PenLine" :to="{ name: 'notices-edit', params: { id: notice.id } }">{{ t('notices.show.edit') }}</AppButton>
                <AppButton v-if="canEdit(notice)" variant="primary" :icon="Send" @click="estimating = true">{{ t('notices.show.send') }}</AppButton>
                <AppButton v-if="canEdit(notice)" variant="danger-soft" :icon="Trash2" :loading="busy === 'remove'" @click="remove">{{ t('notices.show.remove') }}</AppButton>
                <AppButton v-if="canCancel(notice)" variant="danger-soft" :icon="Ban" :loading="busy === 'cancel'" @click="cancel">{{ t('notices.show.cancel') }}</AppButton>
            </template>
        </template>

        <template v-if="notice">
            <section class="card mb-4 space-y-3 p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <StatusBadge :status="notice.status" :tones="STATUS_TONES">{{ t(`notices.status.${notice.status}`) }}</StatusBadge>
                    <span v-for="channel in notice.channels" :key="channel" class="rounded-full bg-subtle px-2.5 py-0.5 text-[12.5px]">{{ t(`notices.channel.${channel}`) }}</span>
                    <span v-if="notice.show_on_website" class="rounded-full bg-subtle px-2.5 py-0.5 text-[12.5px]">{{ t('notices.fields.show_on_website') }}</span>
                    <span v-if="notice.requires_ack" class="rounded-full bg-subtle px-2.5 py-0.5 text-[12.5px]">{{ t('notices.fields.requires_ack') }}</span>
                </div>
                <p class="text-[14px] break-words whitespace-pre-line">{{ textIn(notice.body) }}</p>
                <p v-if="notice.send_at && notice.status === 'scheduled'" class="text-[13px] text-warn">{{ t('notices.sent.goes_at', { time: formatDateTime(notice.send_at) }) }}</p>
                <p v-if="notice.sent_at" class="text-[13px] text-muted">{{ t('notices.show.sent_at', { time: formatDateTime(notice.sent_at) }) }}</p>
                <ul v-if="audienceLines.length" class="list-inside list-disc text-[13px] text-muted">
                    <li v-for="line in audienceLines" :key="line">{{ line }}</li>
                </ul>
                <dl v-if="notice.status !== 'draft'" class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div class="rounded-lg bg-subtle p-3"><dt class="text-[12.5px] text-muted">{{ t('notices.counts.recipients') }}</dt><dd class="tabular text-lg font-semibold">{{ number(notice.counts.recipients) }}</dd></div>
                    <div v-if="notice.channels.includes('sms')" class="rounded-lg bg-subtle p-3"><dt class="text-[12.5px] text-muted">{{ t('notices.counts.sms') }}</dt><dd class="tabular text-lg font-semibold">{{ number(notice.counts.sms) }} <span class="text-[12.5px] font-normal text-muted">({{ t('notices.counts.parts', { count: number(notice.counts.sms_parts) }) }})</span></dd></div>
                    <div class="rounded-lg bg-subtle p-3"><dt class="text-[12.5px] text-muted">{{ t('notices.counts.read') }}</dt><dd class="tabular text-lg font-semibold">{{ number(notice.counts.read) }}</dd></div>
                    <div v-if="notice.requires_ack" class="rounded-lg bg-subtle p-3"><dt class="text-[12.5px] text-muted">{{ t('notices.counts.acknowledged') }}</dt><dd class="tabular text-lg font-semibold">{{ number(notice.counts.acknowledged) }}</dd></div>
                </dl>
                <p v-if="notice.sms_skipped" class="text-[13px] text-warn">{{ t('notices.show.sms_skipped', { count: number(notice.sms_skipped) }) }}</p>
            </section>

            <section v-if="notice.status !== 'draft'" class="card p-4">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2 print:hidden">
                    <h2 class="text-[15px] font-semibold">{{ t('notices.recipients.title') }} <span class="tabular font-normal text-muted">({{ number(meta.total) }})</span></h2>
                    <div class="overflow-x-auto"><AppSegmented v-model="state" :label="t('notices.recipients.title')" size="sm" :options="filters" /></div>
                </div>
                <p v-if="recipients.error.value" class="text-[13.5px] text-bad" role="alert">{{ recipients.error.value.message }}</p>
                <p v-else-if="!rows.length && !recipients.loading.value" class="text-[13.5px] text-muted">{{ t('notices.recipients.empty') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-[13.5px]">
                        <span class="font-medium">{{ row.name }}</span>
                        <span v-if="row.about?.name" class="text-muted">{{ t('notices.board.about', { name: row.about.name }) }}</span>
                        <span class="ms-auto flex items-center gap-3 text-[12.5px]">
                            <span v-if="!row.has_login" class="text-muted">{{ t('notices.recipients.no_login') }}</span>
                            <span v-else-if="row.read_at" class="inline-flex items-center gap-1 text-ok"><Check class="size-3.5" aria-hidden="true" />{{ t('notices.recipients.read_at', { time: formatDateTime(row.read_at) }) }}</span>
                            <span v-else class="text-muted">{{ t('notices.recipients.unread') }}</span>
                            <span v-if="notice.requires_ack && row.on_board" :class="row.acknowledged_at ? 'text-ok' : 'text-warn'">{{ row.acknowledged_at ? t('notices.recipients.acknowledged') : t('notices.recipients.not_acknowledged') }}</span>
                        </span>
                    </li>
                </ul>
                <nav v-if="meta.last_page > 1" class="mt-3 flex items-center justify-center gap-3 print:hidden" :aria-label="t('notices.pages')">
                    <AppButton size="sm" :disabled="meta.current_page <= 1" @click="go(meta.current_page - 1)">{{ t('core.actions.previous') }}</AppButton>
                    <span class="tabular text-[13px] text-muted">{{ number(meta.current_page) }} / {{ number(meta.last_page) }}</span>
                    <AppButton size="sm" :disabled="meta.current_page >= meta.last_page" @click="go(meta.current_page + 1)">{{ t('core.actions.next') }}</AppButton>
                </nav>
            </section>
        </template>

        <EstimateDialog :open="estimating" :api="api" :notice="notice" @close="estimating = false" @sent="refresh" @conflict="refresh" />
    </PageFrame>
</template>
