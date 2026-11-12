<script setup>
import { computed } from 'vue';
import { CalendarClock, Package, Receipt } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import InvoiceList from './InvoiceList.vue';
import SelfServePanel from './SelfServePanel.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDate, formatMoney } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';

/**
 * The client's own billing: the plan it is on, what it costs, and the
 * invoices and credit notes it received. A personal workspace also buys,
 * pays for and changes its plan here (SelfServePanel).
 */
const org = currentOrganization();
const billing = useResource(() => api(`/api/organizations/${org.id}/billing`).then((response) => response.data));
const data = computed(() => billing.data.value);
// Bought and paid online here: personal workspaces (Phase 5C-2) and the companies they became (5C-3).
const selfServe = computed(() => data.value?.self_serve === true);

// The next invoice covers the day after the last one ends.
const nextInvoice = computed(() => {
    if (!data.value?.billed_through) return null;
    const next = new Date(`${data.value.billed_through}T00:00:00Z`);
    next.setUTCDate(next.getUTCDate() + 1);
    return next.toISOString();
});
</script>

<template>
    <PageFrame guide="billing.guide.billing" :guide-settings="{ name: 'rules', query: { module: 'billing' } }" :title="t('billing.client.title')" :description="selfServe ? t('billing.self.text') : t('billing.client.text')" width="full">

        <SelfServePanel v-if="selfServe" @changed="billing.reload()" />

        <SkeletonRows v-if="billing.loading.value && !data" :rows="4" />
        <ErrorState v-else-if="billing.error.value" :error="billing.error.value" @retry="billing.reload()" />

        <template v-else-if="data">
            <div v-if="!selfServe" class="mb-6 grid gap-4 sm:grid-cols-2">
                <div class="card p-5">
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-[13px] font-medium text-fg-2">{{ t('billing.client.plan') }}</p>
                        <Package class="size-4 text-muted" aria-hidden="true" />
                    </div>
                    <p class="mt-2 text-[20px] font-semibold text-fg">{{ data.plan_name }}</p>
                    <p class="tabular mt-1 text-[13px] text-fg-2">
                        <template v-if="data.billed_by_provider">{{ t('billing.client.by_provider', { provider: data.provider }) }}</template>
                        <template v-else-if="data.price_minor !== null">{{ formatMoney({ amount: data.price_minor, currency: data.currency }) }} {{ t(`billing.per.${data.period}`) }}</template>
                        <template v-else>{{ t('billing.client.no_price') }}</template>
                    </p>
                </div>
                <div v-if="!data.billed_by_provider" class="card p-5">
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-[13px] font-medium text-fg-2">{{ t('billing.client.next') }}</p>
                        <CalendarClock class="size-4 text-muted" aria-hidden="true" />
                    </div>
                    <p class="mt-2 text-[20px] font-semibold text-fg">{{ nextInvoice ? formatDate(nextInvoice) : t('billing.client.next_first') }}</p>
                    <p class="mt-1 text-[13px] text-muted">{{ t('billing.client.issued_by', { provider: data.provider }) }}</p>
                </div>
            </div>

            <section v-if="!data.billed_by_provider" class="card">
                <h2 class="border-b border-line px-5 py-3.5 text-[14px] font-semibold text-fg">{{ t('billing.client.invoices') }}</h2>
                <EmptyState v-if="!data.invoices.length" :icon="Receipt" :title="t('billing.client.empty_title')" :text="selfServe ? t('billing.self.empty_text') : t('billing.client.empty_text')" compact />
                <InvoiceList v-else :invoices="data.invoices" base="/billing/invoices" />
            </section>
        </template>
    </PageFrame>
</template>
