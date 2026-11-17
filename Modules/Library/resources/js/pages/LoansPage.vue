<script setup>
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BookUp } from 'lucide-vue-next';
import { AppBadge, AppTabs, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { loanState, loanTone, titleOf } from '../lib';
import LoanActions from '../components/LoanActions.vue';

/**
 * Books out: who has which book and until when, late ones first to chase.
 * Also what came back and what was lost. Give more days or mark a book
 * lost here; taking it back is a scan at the desk.
 */
const api = libraryApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = computed({
    get: () => (typeof route.query.status === 'string' ? route.query.status : 'open'),
    set: (value) => router.replace({ query: { ...route.query, status: value === 'open' ? undefined : value, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ status: status.value, page: page.value, per_page: 25 });
const list = useResource(() => api.loans(query()));
watch(() => [route.query.status, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const tabs = computed(() => ['open', 'overdue', 'returned', 'lost'].map((key) => ({ key, label: t(`library.loans.tabs.${key}`) })));

const exported = computed(() => ({
    module: 'library',
    page: 'library.loans',
    columns: [
        { key: 'title', label: t('library.fields.title'), value: (loan) => titleOf(loan.book?.title) },
        { key: 'copy', label: t('library.copies.number'), value: (loan) => loan.copy?.accession_no },
        { key: 'member', label: t('library.fields.name'), value: (loan) => loan.member?.name },
        { key: 'card', label: t('library.fields.card_no'), value: (loan) => loan.member?.card_no },
        { key: 'issued_on', label: t('library.loans.issued_on'), type: 'date' },
        { key: 'due_on', label: t('library.loans.due_on'), type: 'date' },
        { key: 'returned_on', label: t('library.loans.returned_on'), type: 'date' },
        { key: 'days_late', label: t('library.loans.days_late'), type: 'number' },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.loans({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="library.guide.loans" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.loans.title')" :description="t('library.loans.text')" width="xl" :export="exported">
        <div class="mb-4 overflow-x-auto"><AppTabs v-model="status" :tabs="tabs" :label="t('library.loans.title')" /></div>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="BookUp" :title="t(`library.loans.empty.${status}`)" />
        </div>
        <template v-else>
            <ul class="space-y-2">
                <li v-for="loan in rows" :key="loan.id" class="card flex flex-wrap items-start justify-between gap-3 p-3.5">
                    <div class="min-w-0">
                        <p class="text-[14px] font-semibold text-fg">{{ titleOf(loan.book?.title) }} <span class="text-[12.5px] font-normal text-muted tabular">· {{ loan.copy?.accession_no }}</span></p>
                        <p class="text-[13px] text-fg-2">
                            <RouterLink v-if="loan.member" :to="{ name: 'library-member', params: { id: loan.member.id } }" class="hover:text-brand">{{ loan.member.name }}</RouterLink>
                            <span v-if="loan.member?.detail" class="text-muted"> · {{ loan.member.detail }}</span>
                        </p>
                        <p class="text-[12.5px] text-muted">{{ t('library.loans.line', { issued: formatDate(loan.issued_on), due: formatDate(loan.due_on) }) }}<template v-if="loan.returned_on"> · {{ t('library.loans.back_on', { date: formatDate(loan.returned_on) }) }}</template></p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <AppBadge :tone="loanTone(loanState(loan))">{{ loanState(loan) === 'late' ? t('library.desk.days_late', { n: formatNumber(loan.days_late) }) : t(`library.loan_states.${loanState(loan)}`) }}</AppBadge>
                        <LoanActions :loan="loan" @changed="list.reload()" />
                    </div>
                </li>
            </ul>
            <ListPager class="mt-4" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>
    </PageFrame>
</template>
