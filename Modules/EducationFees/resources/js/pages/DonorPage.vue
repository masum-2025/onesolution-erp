<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { Archive, ArchiveRestore, ArrowLeft, HandCoins, HeartHandshake, Pencil, ReceiptText } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { moveDirection } from '../lib';
import { day, schemeAmount } from '../labels';
import DonorDialog from '../components/DonorDialog.vue';
import GiftDialog from '../components/GiftDialog.vue';

/**
 * A donor's statement: every gift in and every bill or stipend paid out,
 * with the running balance, ready to print or export for the donor; the
 * schemes the fund pays.
 */
const route = useRoute();
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();
const donor = useResource(() => api.donor(route.params.id));
const data = computed(() => donor.data.value?.data ?? null);
const moves = computed(() => data.value?.moves ?? []);
const totals = computed(() => ({
    in: moves.value.filter((move) => move.kind === 'gift').reduce((sum, move) => sum + move.amount_minor, 0),
    out: -moves.value.filter((move) => move.kind !== 'gift').reduce((sum, move) => sum + move.amount_minor, 0),
}));
const can = computed(() => setup.can('scholarships'));

const editing = ref(false);
const giving = ref(false);
const busy = ref(false);
async function archive(status) {
    if (status === 'archived') {
        const confirmed = await confirmAction({ title: t('education_fees.donors.archive_title'), message: t('education_fees.donors.archive_text'), confirmLabel: t('education_fees.donors.archive') });
        if (!confirmed) return;
    }
    busy.value = true;
    try {
        await api.updateDonor(data.value.id, { status, base_version: data.value.version });
        toast.success(t(`education_fees.donors.status_${status}`));
        donor.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const exported = computed(() => ({
    module: 'education_fees',
    page: 'education_fees.donor_statement',
    title: t('education_fees.donors.statement_of', { name: data.value?.name ?? '' }),
    columns: [
        { key: 'moved_on', label: t('education_fees.donors.date'), type: 'date' },
        { key: 'kind', label: t('education_fees.donors.what'), value: (row) => t(`education_fees.donors.moves.${row.kind}`) },
        { key: 'student', label: t('education_fees.dues.csv_columns.name'), value: (row) => row.student?.name ?? '' },
        { key: 'receipt_number', label: t('education_fees.export.number'), value: (row) => row.receipt_number ?? row.reference ?? '' },
        { key: 'amount_minor', label: t('education_fees.donors.amount'), type: 'money', currency: setup.currency.value },
        { key: 'balance_minor', label: t('education_fees.donors.balance'), type: 'money', currency: setup.currency.value },
    ],
    rows: moves.value,
}));
</script>

<template>
    <PageFrame guide="education_fees.guide.donor" :guide-settings="{ name: 'module-settings', params: { module: 'education_fees' } }" :title="data?.name ?? t('education_fees.donors.title')"
        :description="data ? t(`education_fees.donors.kinds.${data.kind}`) : ''" width="xl" :resource="donor" :export="data ? exported : null"
        :not-found="{ icon: HeartHandshake, title: t('education_fees.donors.not_found') }">
        <template #before>
            <AppButton class="mb-3 print:hidden" variant="ghost" size="sm" :to="{ name: 'fees-donors' }" :icon="ArrowLeft">{{ t('education_fees.donors.back') }}</AppButton>
        </template>
        <template #actions>
            <template v-if="data && can">
                <AppButton v-if="data.status === 'active'" variant="primary" :icon="HandCoins" @click="giving = true">{{ t('education_fees.donors.gift') }}</AppButton>
                <AppButton variant="ghost" :icon="Pencil" @click="editing = true">{{ t('core.actions.edit') }}</AppButton>
                <AppButton variant="ghost" :icon="data.status === 'active' ? Archive : ArchiveRestore" :loading="busy" @click="archive(data.status === 'active' ? 'archived' : 'active')">
                    {{ t(data.status === 'active' ? 'education_fees.donors.archive' : 'education_fees.donors.restore') }}
                </AppButton>
            </template>
        </template>

        <template v-if="data">
            <dl class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.donors.given') }}</dt>
                    <dd class="tabular mt-1 text-[18px] font-semibold text-fg">{{ setup.money(totals.in) }}</dd>
                </div>
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.donors.spent') }}</dt>
                    <dd class="tabular mt-1 text-[18px] font-semibold text-fg">{{ setup.money(totals.out) }}</dd>
                </div>
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.donors.balance') }}</dt>
                    <dd class="tabular mt-1 text-[18px] font-semibold" :class="data.balance_minor > 0 ? 'text-ok' : 'text-muted'">{{ setup.money(data.balance_minor) }}</dd>
                </div>
            </dl>
            <p v-if="can && (data.phone || data.email || data.address)" class="mb-5 text-[13px] text-muted">
                <span v-if="data.phone" dir="ltr">{{ data.phone }}</span><template v-if="data.email"> · <span dir="ltr">{{ data.email }}</span></template><template v-if="data.address"> · {{ data.address }}</template>
            </p>

            <section class="card mb-5">
                <header class="flex items-center gap-2 border-b border-line px-5 py-3">
                    <ReceiptText class="size-4 text-muted" aria-hidden="true" />
                    <h2 class="flex-1 text-[13.5px] font-semibold text-fg">{{ t('education_fees.donors.statement') }}</h2>
                </header>
                <EmptyState v-if="!moves.length" :icon="HandCoins" :title="t('education_fees.donors.no_moves')" :text="t('education_fees.donors.no_moves_text')" compact />
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead class="bg-subtle text-start text-[12px] text-muted">
                            <tr>
                                <th class="px-4 py-2 text-start font-medium">{{ t('education_fees.donors.date') }}</th>
                                <th class="px-4 py-2 text-start font-medium">{{ t('education_fees.donors.what') }}</th>
                                <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.donors.in') }}</th>
                                <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.donors.out') }}</th>
                                <th class="px-4 py-2 text-end font-medium">{{ t('education_fees.donors.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="move in moves" :key="move.id">
                                <td class="whitespace-nowrap px-4 py-2">{{ day(move.moved_on) }}</td>
                                <td class="px-4 py-2">
                                    <span class="block text-fg">{{ t(`education_fees.donors.moves.${move.kind}`) }}<template v-if="move.student"> · {{ move.student.name }}</template></span>
                                    <span v-if="move.receipt_number || move.reference || move.note" class="block text-[12px] text-muted">
                                        <RouterLink v-if="move.receipt_id" class="font-mono hover:underline" dir="ltr" :to="{ name: 'fees-receipt', params: { id: move.receipt_id } }">{{ move.receipt_number }}</RouterLink>
                                        <span v-else-if="move.reference" class="font-mono" dir="ltr">{{ move.reference }}</span>
                                        <template v-if="move.note"> · {{ move.note }}</template>
                                    </span>
                                </td>
                                <td class="tabular px-4 py-2 text-end text-ok">{{ moveDirection(move.kind) === 'in' ? setup.money(move.amount_minor) : '' }}</td>
                                <td class="tabular px-4 py-2 text-end text-fg">{{ moveDirection(move.kind) === 'out' ? setup.money(-move.amount_minor) : '' }}</td>
                                <td class="tabular px-4 py-2 text-end font-semibold text-fg">{{ setup.money(move.balance_minor) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[13.5px] font-semibold text-fg">{{ t('education_fees.donors.schemes') }}</h2></header>
                <p v-if="!data.scholarships.length" class="px-5 py-5 text-[13px] text-muted">{{ t('education_fees.donors.no_schemes') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="scheme in data.scholarships" :key="scheme.id">
                        <RouterLink :to="{ name: 'fees-scholarship', params: { id: scheme.id } }" class="flex flex-wrap items-center gap-3 px-5 py-3 hover:bg-subtle/60">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[14px] font-medium text-fg">{{ scheme.name }}</span>
                                <span class="block text-[12.5px] text-muted">{{ schemeAmount(scheme, setup.money, setup.headName) }}</span>
                            </span>
                            <AppBadge v-if="scheme.status === 'closed'" tone="outline">{{ t('education_fees.scholarships.statuses.closed') }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <DonorDialog :open="editing" :donor="data" @close="editing = false" @saved="editing = false; donor.reload()" />
        <GiftDialog :open="giving" :donor="data" @close="giving = false" @saved="giving = false; donor.reload()" />
    </PageFrame>
</template>
