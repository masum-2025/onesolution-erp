<script setup>
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Coins } from 'lucide-vue-next';
import { AppBadge, AppTabs, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { fineTone, titleOf } from '../lib';
import FineActions from '../components/FineActions.vue';

/**
 * Fines for late, lost and damaged books. A due fine is taken at the desk,
 * put on the student's fee bill, or waived with a reason; each is settled
 * once and the list keeps what happened.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const status = computed({
    get: () => (typeof route.query.status === 'string' ? route.query.status : 'due'),
    set: (value) => router.replace({ query: { ...route.query, status: value === 'due' ? undefined : value, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ status: status.value, page: page.value, per_page: 25 });
const list = useResource(() => api.fines(query()));
watch(() => [route.query.status, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const tabs = computed(() => ['due', ...(setup.on('education_fees') ? ['billed'] : []), 'paid', 'waived'].map((key) => ({ key, label: t(`library.fine_status.${key}`) })));

const exported = computed(() => ({
    module: 'library',
    page: 'library.fines',
    columns: [
        { key: 'member', label: t('library.fields.name'), value: (fine) => fine.member?.name },
        { key: 'card', label: t('library.fields.card_no'), value: (fine) => fine.member?.card_no },
        { key: 'title', label: t('library.fields.title'), value: (fine) => titleOf(fine.book?.title) },
        { key: 'kind', label: t('library.fines.kind'), value: (fine) => t(`library.fine_kinds.${fine.kind}`) },
        { key: 'days_late', label: t('library.loans.days_late'), type: 'number' },
        { key: 'amount_minor', label: t('library.fines.amount'), type: 'money' },
        { key: 'status', label: t('library.fines.state'), value: (fine) => t(`library.fine_status.${fine.status}`) },
        { key: 'created_at', label: t('library.fines.charged_on'), type: 'date' },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.fines({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="library.guide.fines" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.fines.title')" :description="t('library.fines.text')" width="xl" :export="exported">
        <div class="mb-4 overflow-x-auto"><AppTabs v-model="status" :tabs="tabs" :label="t('library.fines.title')" /></div>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="Coins" :title="t(`library.fines.empty.${status}`)" />
        </div>
        <template v-else>
            <ul class="space-y-2">
                <li v-for="fine in rows" :key="fine.id" class="card flex flex-wrap items-start justify-between gap-3 p-3.5">
                    <div class="min-w-0">
                        <p class="text-[14px] font-semibold text-fg tabular">{{ formatMoney({ amount: fine.amount_minor, currency: fine.currency }) }} <span class="font-normal text-muted">· {{ t(`library.fine_kinds.${fine.kind}`) }}</span></p>
                        <p class="text-[13px] text-fg-2">
                            <RouterLink v-if="fine.member" :to="{ name: 'library-member', params: { id: fine.member.id } }" class="hover:text-brand">{{ fine.member.name }}</RouterLink>
                            <span v-if="fine.member?.detail" class="text-muted"> · {{ fine.member.detail }}</span>
                        </p>
                        <p class="text-[12.5px] text-muted">
                            {{ titleOf(fine.book?.title) }} · {{ formatDate(fine.created_at) }}
                            <template v-if="fine.bill_number"> · {{ t('library.fines.bill_no', { number: fine.bill_number }) }}</template>
                            <template v-if="fine.method"> · {{ t(`library.methods.${fine.method}`) }}</template>
                            <template v-if="fine.reason"> · {{ fine.reason }}</template>
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <AppBadge :tone="fineTone(fine.status)">{{ t(`library.fine_status.${fine.status}`) }}</AppBadge>
                        <FineActions :fine="fine" :student="fine.member?.type === 'student'" @changed="list.reload()" />
                    </div>
                </li>
            </ul>
            <ListPager class="mt-4" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>
    </PageFrame>
</template>
