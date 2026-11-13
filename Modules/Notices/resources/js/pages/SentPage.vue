<script setup>
import { computed, ref, watch } from 'vue';
import { Megaphone, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDateTime, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { noticesApi } from '../api';
import { STATUS_TONES } from '../lib';

/**
 * Notices written and sent at this unit (and below): drafts, scheduled,
 * sent. Counts of people, SMS, read and acknowledged. Without notices.view
 * a sender sees only their own (the server decides).
 */
const api = noticesApi(currentOrganization().id);
const status = ref('');
const page = ref(1);
const list = useResource(() => api.list({ status: status.value, page: page.value }));
watch(status, () => { page.value = 1; list.reload(); });
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? { current_page: 1, last_page: 1, total: 0 });
const go = (next) => { page.value = next; list.reload(); };
const canSend = computed(() => can('notices.send'));

const options = computed(() => [{ value: '', label: t('notices.status.all') }, ...['draft', 'scheduled', 'sending', 'sent', 'cancelled'].map((value) => ({ value, label: t(`notices.status.${value}`) }))]);
const number = (value) => formatNumber(value ?? 0);
const exported = computed(() => ({
    module: 'notices',
    page: 'notices.sent',
    columns: [
        { key: 'title', label: t('notices.fields.title') }, { key: 'status', label: t('notices.fields.status') }, { key: 'when', label: t('notices.fields.when') },
        { key: 'recipients', label: t('notices.counts.recipients'), type: 'number' }, { key: 'sms', label: t('notices.counts.sms'), type: 'number' },
        { key: 'read', label: t('notices.counts.read'), type: 'number' }, { key: 'acknowledged', label: t('notices.counts.acknowledged'), type: 'number' },
    ],
    rows: rows.value.map((notice) => ({
        title: textIn(notice.title), status: t(`notices.status.${notice.status}`), when: notice.sent_at ? formatDateTime(notice.sent_at) : notice.send_at ? formatDateTime(notice.send_at) : '',
        recipients: notice.counts.recipients, sms: notice.counts.sms, read: notice.counts.read, acknowledged: notice.counts.acknowledged,
    })),
}));
</script>

<template>
    <PageFrame
        guide="notices.guide.sent"
        :title="t('notices.sent.title')"
        :description="t('notices.sent.text')"
        :resource="list"
        :export="exported"
    >
        <template #actions>
            <AppButton v-if="canSend" variant="primary" :icon="Plus" :to="{ name: 'notices-new' }">{{ t('notices.sent.new') }}</AppButton>
        </template>

        <div class="mb-3 overflow-x-auto print:hidden">
            <AppSegmented v-model="status" :label="t('notices.fields.status')" size="sm" :options="options" />
        </div>

        <section v-if="!rows.length" class="card">
            <EmptyState :icon="Megaphone" :title="t('notices.sent.empty_title')" :text="t('notices.sent.empty_text')">
                <AppButton v-if="canSend" variant="primary" :icon="Plus" :to="{ name: 'notices-new' }">{{ t('notices.sent.new') }}</AppButton>
            </EmptyState>
        </section>
        <ul v-else class="space-y-2">
            <li v-for="notice in rows" :key="notice.id">
                <router-link :to="{ name: 'notices-show', params: { id: notice.id } }" class="card block p-4 transition-colors hover:bg-subtle/60">
                    <span class="flex flex-wrap items-center gap-2">
                        <span class="text-[15px] font-semibold">{{ textIn(notice.title) }}</span>
                        <StatusBadge :status="notice.status" :tones="STATUS_TONES">{{ t(`notices.status.${notice.status}`) }}</StatusBadge>
                        <span class="ms-auto text-[12.5px] text-muted">{{ notice.sent_at ? formatDateTime(notice.sent_at) : notice.send_at ? t('notices.sent.goes_at', { time: formatDateTime(notice.send_at) }) : formatDateTime(notice.created_at) }}</span>
                    </span>
                    <span class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-muted">
                        <span>{{ t('notices.counts.recipients') }}: <b class="tabular text-fg">{{ number(notice.counts.recipients) }}</b></span>
                        <span v-if="notice.channels.includes('sms')">{{ t('notices.counts.sms') }}: <b class="tabular text-fg">{{ number(notice.counts.sms) }}</b></span>
                        <span>{{ t('notices.counts.read') }}: <b class="tabular text-fg">{{ number(notice.counts.read) }}</b></span>
                        <span v-if="notice.requires_ack">{{ t('notices.counts.acknowledged') }}: <b class="tabular text-fg">{{ number(notice.counts.acknowledged) }}</b></span>
                    </span>
                </router-link>
            </li>
        </ul>
        <nav v-if="meta.last_page > 1" class="mt-3 flex items-center justify-center gap-3 print:hidden" :aria-label="t('notices.pages')">
            <AppButton size="sm" :disabled="meta.current_page <= 1" @click="go(meta.current_page - 1)">{{ t('core.actions.previous') }}</AppButton>
            <span class="tabular text-[13px] text-muted">{{ number(meta.current_page) }} / {{ number(meta.last_page) }}</span>
            <AppButton size="sm" :disabled="meta.current_page >= meta.last_page" @click="go(meta.current_page + 1)">{{ t('core.actions.next') }}</AppButton>
        </nav>
    </PageFrame>
</template>
