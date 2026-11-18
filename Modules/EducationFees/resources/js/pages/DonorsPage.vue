<script setup>
import { computed, ref, watch } from 'vue';
import { HandCoins, HeartHandshake, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import DonorDialog from '../components/DonorDialog.vue';
import GiftDialog from '../components/GiftDialog.vue';

/** People and organizations that fund scholarships, each with what their fund holds now; a gift is recorded from here. */
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const tab = ref('active');
const tabs = computed(() => ['active', 'archived'].map((key) => ({ key, label: t(`education_fees.donors.tabs.${key}`) })));
const list = useResource(() => api.donors({ status: tab.value }));
watch(tab, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const total = computed(() => rows.value.reduce((sum, donor) => sum + (donor.balance_minor ?? 0), 0));

const adding = ref(false);
const giftTo = ref(null);

const exported = computed(() => ({
    module: 'education_fees',
    page: 'education_fees.donors',
    columns: [
        { key: 'name', label: t('education_fees.donors.name') },
        { key: 'kind', label: t('education_fees.donors.kind'), value: (row) => t(`education_fees.donors.kinds.${row.kind}`) },
        ...(setup.can('scholarships') ? [{ key: 'phone', label: t('education_fees.donors.phone') }, { key: 'email', label: t('education_fees.donors.email') }] : []),
        { key: 'balance_minor', label: t('education_fees.donors.balance'), type: 'money', currency: setup.currency.value },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="education_fees.guide.donors" :guide-settings="{ name: 'module-settings', params: { module: 'education_fees' } }" :title="t('education_fees.donors.title')" :description="t('education_fees.donors.text')" width="full" :export="exported">
        <template #actions>
            <AppButton v-if="setup.can('scholarships')" variant="primary" :icon="Plus" @click="adding = true">{{ t('education_fees.donors.add') }}</AppButton>
        </template>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 print:hidden">
            <AppTabs v-model="tab" :tabs="tabs" :label="t('education_fees.donors.title')" />
            <p v-if="rows.length" class="text-[13px] text-muted">{{ t('education_fees.donors.total_held') }} <span class="tabular font-semibold text-fg">{{ setup.money(total) }}</span></p>
        </div>
        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!rows.length" :icon="HeartHandshake" :title="t('education_fees.donors.empty')" :text="t('education_fees.donors.empty_text')" compact>
                <AppButton v-if="setup.can('scholarships') && tab === 'active'" variant="primary" :icon="Plus" @click="adding = true">{{ t('education_fees.donors.add') }}</AppButton>
            </EmptyState>
            <ul v-else class="divide-y divide-line">
                <li v-for="donor in rows" :key="donor.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <RouterLink :to="{ name: 'fees-donor', params: { id: donor.id } }" class="min-w-0 basis-full hover:underline sm:basis-0 sm:flex-1">
                        <span class="block truncate text-[14px] font-medium text-fg">{{ donor.name }}</span>
                        <span class="block text-[12.5px] text-muted">{{ t(`education_fees.donors.kinds.${donor.kind}`) }}<template v-if="donor.phone"> · <span dir="ltr">{{ donor.phone }}</span></template></span>
                    </RouterLink>
                    <AppBadge v-if="donor.show_name" tone="neutral">{{ t('education_fees.donors.named') }}</AppBadge>
                    <span class="tabular ms-auto w-36 text-end text-[14px] font-semibold" :class="donor.balance_minor > 0 ? 'text-fg' : 'text-muted'">{{ setup.money(donor.balance_minor) }}</span>
                    <AppButton v-if="setup.can('scholarships') && donor.status === 'active'" class="print:hidden" size="sm" variant="secondary" :icon="HandCoins" @click="giftTo = donor">{{ t('education_fees.donors.gift') }}</AppButton>
                </li>
            </ul>
        </section>
        <DonorDialog :open="adding" @close="adding = false" @saved="adding = false; list.reload()" />
        <GiftDialog :open="giftTo !== null" :donor="giftTo" @close="giftTo = null" @saved="giftTo = null; list.reload()" />
    </PageFrame>
</template>
