<script setup>
import { computed, ref, watch } from 'vue';
import { GraduationCap, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { useRouter } from 'vue-router';
import { t } from '@/lib/i18n';
import { formatNumber } from '@/lib/format';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { requestTone, seatsLeft } from '../lib';
import { schemeAmount } from '../labels';
import SchemeDialog from '../components/SchemeDialog.vue';

/** Scholarship schemes at the unit and below: who pays (the institution or a donor), how much, how many students. */
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();
const router = useRouter();

const tab = ref('open');
const tabs = computed(() => ['open', 'closed', 'all'].map((key) => ({ key, label: t(`education_fees.scholarships.tabs.${key}`) })));
const list = useResource(() => api.scholarships(tab.value === 'all' ? {} : { status: tab.value }));
watch(tab, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const donors = useResource(() => api.donors({}));

const adding = ref(false);
function saved(scheme) {
    adding.value = false;
    router.push({ name: 'fees-scholarship', params: { id: scheme.id } });
}

const exported = computed(() => ({
    module: 'education_fees',
    page: 'education_fees.scholarships',
    columns: [
        { key: 'name', label: t('education_fees.scholarships.name') },
        { key: 'pays_as', label: t('education_fees.scholarships.pays_as'), value: (row) => t(`education_fees.scholarships.pays_as_kinds.${row.pays_as}`) },
        { key: 'donor_name', label: t('education_fees.scholarships.donor'), value: (row) => row.donor_name ?? '' },
        { key: 'amount', label: t('education_fees.scholarships.gives'), value: (row) => schemeAmount(row, setup.money, setup.headName) },
        { key: 'awarded', label: t('education_fees.scholarships.students') },
        { key: 'waiting', label: t('education_fees.scholarships.waiting') },
        { key: 'starts_on', label: t('education_fees.discount.starts_on'), type: 'date' },
        { key: 'ends_on', label: t('education_fees.discount.ends_on'), type: 'date' },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="education_fees.guide.scholarships" :guide-settings="{ name: 'module-settings', params: { module: 'education_fees' } }" :title="t('education_fees.scholarships.title')" :description="t('education_fees.scholarships.text')" width="full" :export="exported">
        <template #actions>
            <AppButton v-if="setup.can('scholarships')" variant="primary" :icon="Plus" @click="adding = true">{{ t('education_fees.scholarships.add') }}</AppButton>
        </template>
        <div class="mb-4 overflow-x-auto print:hidden"><AppTabs v-model="tab" :tabs="tabs" :label="t('education_fees.scholarships.title')" /></div>
        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!rows.length" :icon="GraduationCap" :title="t('education_fees.scholarships.empty')" :text="t('education_fees.scholarships.empty_text')" compact>
                <AppButton v-if="setup.can('scholarships')" variant="primary" :icon="Plus" @click="adding = true">{{ t('education_fees.scholarships.add') }}</AppButton>
            </EmptyState>
            <ul v-else class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'fees-scholarship', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 transition hover:bg-subtle/60">
                        <span class="min-w-0 basis-full sm:basis-0 sm:flex-1">
                            <span class="block truncate text-[14px] font-medium text-fg">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted">{{ schemeAmount(row, setup.money, setup.headName) }}<template v-if="row.donor_name"> · {{ row.donor_name }}</template></span>
                        </span>
                        <AppBadge :tone="row.pays_as === 'fund' ? 'brand' : 'neutral'">{{ t(`education_fees.scholarships.pays_as_kinds.${row.pays_as}`) }}</AppBadge>
                        <AppBadge v-if="row.waiting" tone="warn" dot>{{ t('education_fees.scholarships.waiting_count', { count: row.waiting }) }}</AppBadge>
                        <AppBadge v-if="row.status === 'closed'" :tone="requestTone(row.status)">{{ t('education_fees.scholarships.statuses.closed') }}</AppBadge>
                        <span class="tabular ms-auto w-36 text-end text-[13px] text-muted">
                            {{ t('education_fees.scholarships.students_count', { count: row.awarded ?? 0 }) }}<template v-if="seatsLeft(row) !== null"> / {{ formatNumber(row.seats) }}</template>
                        </span>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <SchemeDialog :open="adding" :donors="donors.data.value?.data ?? []" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
