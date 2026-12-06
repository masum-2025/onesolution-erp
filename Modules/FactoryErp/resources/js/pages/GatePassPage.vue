<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Printer } from 'lucide-vue-next';
import { PageFrame, PaperFooter, PaperHead } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { paperUnit } from '@/lib/paper';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * A gate pass for one sending of a job order (its own paper, A5 or A4):
 * the company, the vendor, the job order, order and stage, the day, the
 * pieces per variant and their total, and lines to sign (issued by, gate,
 * received by the vendor). Voided rows are left out.
 */
const route = useRoute();
const api = factoryApi(currentOrganization().id);
const view = useResource(() => api.jobOrder(route.params.id));
const job = computed(() => view.data.value?.data ?? null);
const number = computed(() => (job.value ? `${job.value.number}/${route.params.pass}` : ''));
const rows = computed(() => (job.value?.moves ?? []).filter((move) => move.kind === 'send' && !move.voided_at && move.gate_pass_no === number.value));
const total = computed(() => rows.value.reduce((sum, row) => sum + row.quantity, 0));
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'long', timeZone: 'UTC' });
const company = currentOrganization().name;
const printPage = () => window.print();
</script>

<template>
    <PageFrame :title="t('factory_erp.gate_pass.title', { no: number })" :description="t('factory_erp.gate_pass.text')" :resource="view" width="md" own-paper>
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-job-order', params: { id: route.params.id } }">{{ t('factory_erp.gate_pass.back') }}</AppButton>
            <AppButton variant="primary" :icon="Printer" :disabled="!rows.length" @click="printPage">{{ t('factory_erp.gate_pass.print') }}</AppButton>
        </template>
        <article v-if="job" class="paper card p-6">
            <header class="flex flex-wrap items-start justify-between gap-3 border-b border-line pb-3">
                <PaperHead :name="company" :unit="paperUnit()" />
                <div class="text-end text-[13px]">
                    <p class="text-[15px] font-semibold">{{ t('factory_erp.gate_pass.heading') }}</p>
                    <p class="font-mono font-semibold" dir="ltr">{{ number }}</p>
                    <p v-if="rows.length" class="text-muted">{{ day(rows[0].moved_on) }}</p>
                </div>
            </header>
            <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px]">
                <div><dt class="text-muted">{{ t('factory_erp.jobs.vendor') }}</dt><dd class="font-medium">{{ job.vendor?.name ?? '—' }}<span v-if="job.vendor?.phone" class="text-muted" dir="ltr"> · {{ job.vendor.phone }}</span></dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.gate_pass.job') }}</dt><dd class="font-medium" dir="ltr">{{ job.number }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.jobs.order') }}</dt><dd class="font-medium">{{ job.order.number }} · {{ job.order.style_code }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.gate_pass.work') }}</dt><dd class="font-medium">{{ job.stage.name }}</dd></div>
            </dl>
            <table class="mt-4 w-full text-[13px]">
                <thead>
                    <tr class="border-b border-line text-[12px] text-muted">
                        <th scope="col" class="py-1.5 text-start font-medium">{{ t('factory_erp.bundles.cols.variant') }}</th>
                        <th scope="col" class="py-1.5 text-end font-medium">{{ t('factory_erp.jobs.pieces') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="row in rows" :key="row.id">
                        <td class="py-1.5">{{ row.label || t('factory_erp.sheet.pieces') }}</td>
                        <td class="tabular py-1.5 text-end">{{ formatNumber(row.quantity) }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-line font-semibold">
                        <td class="py-1.5">{{ t('factory_erp.gate_pass.total') }}</td>
                        <td class="tabular py-1.5 text-end">{{ formatNumber(total) }}</td>
                    </tr>
                </tfoot>
            </table>
            <p v-if="!rows.length" class="mt-4 text-[13px] text-muted">{{ t('factory_erp.gate_pass.empty') }}</p>
            <footer class="mt-12 grid grid-cols-3 gap-4 text-center text-[12px] text-muted">
                <p class="border-t border-line pt-1">{{ t('factory_erp.gate_pass.issued_by') }}</p>
                <p class="border-t border-line pt-1">{{ t('factory_erp.gate_pass.gate') }}</p>
                <p class="border-t border-line pt-1">{{ t('factory_erp.gate_pass.received_by') }}</p>
            </footer>
            <PaperFooter />
        </article>
    </PageFrame>
</template>

<style scoped>
@media print {
    .paper {
        border: 0;
        box-shadow: none;
        padding: 0;
    }
}
</style>
