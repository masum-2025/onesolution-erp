<script setup>
import { computed, ref } from 'vue';
import { Check, ChevronDown, Megaphone } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDateTime, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { boardApi } from '../api';

/**
 * One's own notice board (staff, or a student or guardian in the portal):
 * newest first, unread marked. Opening a notice marks it read; a notice that
 * asks for it has an "I have read and understood" button. Only one's own
 * rows ever come back. Text is shown as text, never as HTML.
 */
const props = defineProps({ portal: Boolean });
const emit = defineEmits(['unread']);
const api = boardApi(props.portal);

const rows = ref([]);
const page = ref(1);
const last = ref(1);
const unread = ref(0);
const list = useResource(async (next = 1) => {
    const result = await api.list({ page: next });
    rows.value = next === 1 ? result.data : [...rows.value, ...result.data];
    page.value = result.meta.current_page;
    last.value = result.meta.last_page;
    unread.value = result.meta.unread;
    emit('unread', unread.value);

    return result;
});

const openId = ref('');
const busy = ref('');
const isUnread = (row) => !row.read_at;

function replace(updated) {
    rows.value = rows.value.map((row) => (row.id === updated.id ? updated : row));
}

async function open(row) {
    openId.value = openId.value === row.id ? '' : row.id;
    if (openId.value !== row.id || !isUnread(row)) return;
    try {
        const was = unread.value;
        replace((await api.read(row.id)).data);
        unread.value = Math.max(0, was - 1);
        emit('unread', unread.value);
    } catch {
        // Reading it still works; the mark is tried again next time.
    }
}

async function acknowledge(row) {
    busy.value = row.id;
    try {
        const was = unread.value;
        const wasUnread = isUnread(row);
        replace((await api.acknowledge(row.id)).data);
        unread.value = wasUnread ? Math.max(0, was - 1) : was;
        emit('unread', unread.value);
        toast.success(t('notices.board.acknowledged_done'));
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}

const more = () => list.reload(page.value + 1);
const loadingFirst = computed(() => list.loading.value && !rows.value.length);
defineExpose({ reload: () => list.reload(1) });
</script>

<template>
    <SkeletonRows v-if="loadingFirst" :rows="4" />
    <ErrorState v-else-if="list.error.value && !rows.length" :error="list.error.value" @retry="list.reload(1)" />
    <section v-else-if="!rows.length" class="card">
        <EmptyState :icon="Megaphone" :title="t('notices.board.empty_title')" :text="t('notices.board.empty_text')" />
    </section>
    <div v-else class="space-y-2">
        <p v-if="unread" class="text-[13px] text-muted" aria-live="polite">{{ t('notices.board.unread_count', { count: formatNumber(unread) }) }}</p>
        <article v-for="row in rows" :key="row.id" class="card overflow-hidden" :class="isUnread(row) ? 'ring-1 ring-brand/40' : ''">
            <button type="button" class="flex w-full items-start gap-3 p-4 text-start" :aria-expanded="openId === row.id" @click="open(row)">
                <span class="mt-1.5 size-2.5 shrink-0 rounded-full" :class="isUnread(row) ? 'bg-brand' : 'bg-transparent'" aria-hidden="true"></span>
                <span class="min-w-0 flex-1">
                    <span class="flex flex-wrap items-center gap-2">
                        <span class="text-[15px]" :class="isUnread(row) ? 'font-semibold' : 'font-medium'">{{ row.title }}</span>
                        <AppBadge v-if="isUnread(row)" tone="brand">{{ t('notices.board.unread') }}</AppBadge>
                        <AppBadge v-if="row.requires_ack && !row.acknowledged_at" tone="warn">{{ t('notices.board.needs_ack') }}</AppBadge>
                    </span>
                    <span v-if="row.about?.name" class="block text-[12.5px] text-muted">{{ t('notices.board.about', { name: row.about.name }) }}</span>
                    <span class="block text-[12.5px] text-muted">{{ formatDateTime(row.sent_at) }}</span>
                </span>
                <ChevronDown class="mt-1 size-4 shrink-0 text-muted transition-transform" :class="openId === row.id ? 'rotate-180' : ''" aria-hidden="true" />
            </button>
            <div v-if="openId === row.id" class="border-t border-line px-4 py-3">
                <p class="text-[14px] break-words whitespace-pre-line">{{ row.body }}</p>
                <div v-if="row.requires_ack" class="mt-3">
                    <p v-if="row.acknowledged_at" class="inline-flex items-center gap-1.5 text-[13px] text-ok"><Check class="size-4" aria-hidden="true" />{{ t('notices.board.acknowledged_at', { time: formatDateTime(row.acknowledged_at) }) }}</p>
                    <AppButton v-else variant="primary" :icon="Check" :loading="busy === row.id" @click="acknowledge(row)">{{ t('notices.board.acknowledge') }}</AppButton>
                </div>
            </div>
        </article>
        <div v-if="page < last" class="flex justify-center pt-2">
            <AppButton :loading="list.loading.value" @click="more">{{ t('notices.board.more') }}</AppButton>
        </div>
    </div>
</template>
