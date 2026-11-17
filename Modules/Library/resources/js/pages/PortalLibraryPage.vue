<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { BookOpen, ExternalLink, FileText, UserX } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalLibraryApi } from '../api';
import { fineTone, loanState, loanTone, titleOf } from '../lib';

/**
 * A student's library in the client's portal: the books they have and when
 * each is due, fines still owed, and the class's e-books to read. A parent
 * opening it from a child's record sees the child's.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalLibraryApi.view(record.value));
watch(record, () => view.reload());
const data = computed(() => view.data.value?.data ?? null);
const open = computed(() => (data.value?.loans ?? []).filter((loan) => loan.status === 'open'));
const past = computed(() => (data.value?.loans ?? []).filter((loan) => loan.status !== 'open'));

const busy = ref(null);
async function read(ebook) {
    busy.value = ebook.id;
    const tab = window.open('', '_blank');
    if (tab) tab.opener = null;
    try {
        const url = (await portalLibraryApi.ebookLink(ebook.id, record.value)).data.url;
        if (tab) tab.location.href = url;
        else window.location.href = url;
    } catch (error) {
        tab?.close();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <PageFrame guide="library.guide.portal" :title="t('library.portal.title')" :description="data?.student ? t('library.portal.text', { name: data.student.name }) : ''" width="lg">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="4" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('library.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <div v-else-if="data" class="space-y-4">
            <p v-if="!data.member" class="card p-4 text-[13.5px] text-muted">{{ t('library.portal.no_card') }}</p>
            <template v-else>
                <div class="flex flex-wrap gap-1.5">
                    <AppBadge tone="outline">{{ t('library.fields.card_n', { card: data.member.card_no }) }}</AppBadge>
                    <AppBadge :tone="data.member.is_active ? 'ok' : 'neutral'">{{ t(data.member.is_active ? 'library.members.active' : 'library.members.stopped') }}</AppBadge>
                    <AppBadge v-if="data.member.expires_on" tone="outline">{{ t('library.members.until', { date: formatDate(data.member.expires_on) }) }}</AppBadge>
                </div>

                <section class="card p-4">
                    <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.portal.have_now') }}</h2>
                    <EmptyState v-if="!open.length" :icon="BookOpen" :title="t('library.portal.none_now')" />
                    <ul v-else class="divide-y divide-line">
                        <li v-for="loan in open" :key="loan.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-[13px]">
                            <span class="min-w-0 font-medium text-fg">{{ titleOf(loan.book?.title) }}</span>
                            <AppBadge :tone="loanTone(loanState(loan))">{{ loanState(loan) === 'late' ? t('library.portal.late', { n: formatNumber(loan.days_late) }) : t('library.desk.due_on', { date: formatDate(loan.due_on) }) }}</AppBadge>
                        </li>
                    </ul>
                </section>

                <section v-if="data.fines.length" class="card p-4">
                    <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.portal.fines') }}</h2>
                    <ul class="divide-y divide-line">
                        <li v-for="fine in data.fines" :key="fine.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-[13px]">
                            <span class="min-w-0">{{ titleOf(fine.book?.title) }} · {{ t(`library.fine_kinds.${fine.kind}`) }}</span>
                            <span class="flex items-center gap-2">
                                <span class="font-medium tabular">{{ formatMoney({ amount: fine.amount_minor, currency: fine.currency }) }}</span>
                                <AppBadge :tone="fineTone(fine.status)">{{ t(`library.portal.fine_status.${fine.status}`) }}</AppBadge>
                            </span>
                        </li>
                    </ul>
                </section>

                <section v-if="past.length" class="card p-4">
                    <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.portal.read_before') }}</h2>
                    <ul class="divide-y divide-line">
                        <li v-for="loan in past" :key="loan.id" class="flex flex-wrap justify-between gap-2 py-2 text-[13px]">
                            <span class="min-w-0 text-fg">{{ titleOf(loan.book?.title) }}</span>
                            <span class="text-muted">{{ loan.returned_on ? formatDate(loan.returned_on) : t(`library.loan_states.${loan.status}`) }}</span>
                        </li>
                    </ul>
                </section>
            </template>

            <section class="card p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.portal.ebooks') }}</h2>
                <EmptyState v-if="!data.ebooks.length" :icon="FileText" :title="t('library.portal.no_ebooks')" />
                <ul v-else class="grid gap-3 sm:grid-cols-2">
                    <li v-for="ebook in data.ebooks" :key="ebook.id" class="flex gap-3 rounded-xl border border-line p-3">
                        <img v-if="ebook.cover_url" :src="ebook.cover_url" alt="" class="h-20 w-14 shrink-0 rounded-md object-cover" loading="lazy" />
                        <div v-else class="grid h-20 w-14 shrink-0 place-items-center rounded-md bg-surface-2 text-muted"><FileText class="size-5" aria-hidden="true" /></div>
                        <div class="min-w-0 flex-1">
                            <p class="line-clamp-2 text-[13.5px] font-medium text-fg">{{ titleOf(ebook.title) }}</p>
                            <p class="truncate text-[12px] text-muted">{{ ebook.authors }}</p>
                            <AppButton class="mt-1.5" size="sm" variant="primary" :icon="ExternalLink" :loading="busy === ebook.id" @click="read(ebook)">{{ t('library.ebooks.read') }}</AppButton>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
