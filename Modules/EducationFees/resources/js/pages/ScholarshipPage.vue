<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Banknote, GraduationCap, Lock, LockOpen, Pencil, UserPlus, Users, Wallet, XCircle } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { formatNumber } from '@/lib/format';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { requestTone, seatsLeft } from '../lib';
import { day, schemeAmount } from '../labels';
import ChooseStudentsDialog from '../components/ChooseStudentsDialog.vue';
import ReasonDialog from '../components/ReasonDialog.vue';
import SchemeDialog from '../components/SchemeDialog.vue';
import StipendDialog from '../components/StipendDialog.vue';

/**
 * One scholarship: what it gives, who pays (and what the donor's fund holds),
 * its students with their state, choosing more, paying due bills from the
 * fund now, stipends, ending a student's scholarship, closing the scheme.
 */
const route = useRoute();
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();
const scheme = useResource(() => api.scholarship(route.params.id));
const data = computed(() => scheme.data.value?.data ?? null);
const awards = computed(() => data.value?.awards ?? []);
const people = computed(() => data.value?.people ?? {});
const counts = computed(() => ({
    awarded: awards.value.filter((award) => award.status === 'active').length,
    waiting: awards.value.filter((award) => award.status === 'pending').length,
}));
const left = computed(() => (data.value ? seatsLeft({ ...data.value, ...counts.value }) : null));
const can = computed(() => setup.can('scholarships'));
const donors = useResource(() => api.donors({}));

const editing = ref(false);
const choosing = ref(false);
const stipendFor = ref(null);
const ending = ref(null);
const busy = ref(false);

async function payBills() {
    const confirmed = await confirmAction({ title: t('education_fees.scholarships.pay_title'), message: t('education_fees.scholarships.pay_text', { amount: setup.money(data.value.balance_minor) }), confirmLabel: t('education_fees.scholarships.pay') });
    if (!confirmed) return;
    busy.value = true;
    try {
        const { data: paid } = await api.payBills(data.value.id);
        toast.success(paid.paid_minor ? t('education_fees.scholarships.paid', { amount: setup.money(paid.paid_minor) }) : t('education_fees.scholarships.paid_none'));
        scheme.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

async function setStatus(status) {
    if (status === 'closed') {
        const confirmed = await confirmAction({ title: t('education_fees.scholarships.close_title'), message: t('education_fees.scholarships.close_text'), confirmLabel: t('education_fees.scholarships.close') });
        if (!confirmed) return;
    }
    busy.value = true;
    try {
        await api.updateScholarship(data.value.id, { status, base_version: data.value.version });
        toast.success(t(`education_fees.scholarships.status_${status}`));
        scheme.reload();
    } catch (error) {
        toast.error(error.message);
        if (error.status === 409) scheme.reload();
    } finally {
        busy.value = false;
    }
}

async function endAward(note) {
    busy.value = true;
    try {
        await api.endAward(ending.value.id, { ends_on: setup.today.value, note, base_version: ending.value.version });
        toast.success(t('education_fees.scholarships.ended'));
        ending.value = null;
        scheme.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const exported = computed(() => ({
    module: 'education_fees',
    page: 'education_fees.scholarship',
    columns: [
        { key: 'code', label: t('education_fees.dues.csv_columns.code'), value: (row) => row.student?.code ?? '' },
        { key: 'name', label: t('education_fees.dues.csv_columns.name'), value: (row) => row.student?.name ?? '' },
        { key: 'status', label: t('education_fees.export.status'), value: (row) => t(`education_fees.request_statuses.${row.status}`) },
        { key: 'starts_on', label: t('education_fees.discount.starts_on'), type: 'date' },
        { key: 'ends_on', label: t('education_fees.discount.ends_on'), type: 'date' },
    ],
    rows: awards.value,
}));
</script>

<template>
    <PageFrame guide="education_fees.guide.scholarship" :guide-settings="{ name: 'module-settings', params: { module: 'education_fees' } }" :title="data?.name ?? t('education_fees.scholarships.title')"
        :description="data ? schemeAmount(data, setup.money, setup.headName) : ''" width="xl" :resource="scheme" :export="data ? exported : null"
        :not-found="{ icon: GraduationCap, title: t('education_fees.scholarships.not_found') }">
        <template #before>
            <AppButton class="mb-3 print:hidden" variant="ghost" size="sm" :to="{ name: 'fees-scholarships' }" :icon="ArrowLeft">{{ t('education_fees.scholarships.back') }}</AppButton>
        </template>
        <template #actions>
            <template v-if="data && can">
                <AppButton v-if="data.status === 'open'" variant="primary" :icon="UserPlus" @click="choosing = true">{{ t('education_fees.scholarships.choose') }}</AppButton>
                <AppButton v-if="data.pays_as === 'fund' && counts.awarded" variant="secondary" :icon="Banknote" :loading="busy" @click="payBills">{{ t('education_fees.scholarships.pay') }}</AppButton>
                <AppButton variant="ghost" :icon="Pencil" @click="editing = true">{{ t('core.actions.edit') }}</AppButton>
                <AppButton variant="ghost" :icon="data.status === 'open' ? Lock : LockOpen" :loading="busy" @click="setStatus(data.status === 'open' ? 'closed' : 'open')">
                    {{ t(data.status === 'open' ? 'education_fees.scholarships.close' : 'education_fees.scholarships.reopen') }}
                </AppButton>
            </template>
        </template>

        <template v-if="data">
            <dl class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.scholarships.pays_as') }}</dt>
                    <dd class="mt-1 text-[14px] font-semibold text-fg">{{ t(`education_fees.scholarships.pays_as_kinds.${data.pays_as}`) }}</dd>
                    <dd v-if="data.donor_name" class="text-[12.5px] text-muted"><RouterLink class="text-brand hover:underline" :to="{ name: 'fees-donor', params: { id: data.donor_id } }">{{ data.donor_name }}</RouterLink></dd>
                </div>
                <div v-if="data.pays_as === 'fund'" class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.scholarships.fund_holds') }}</dt>
                    <dd class="tabular mt-1 text-[18px] font-semibold" :class="data.balance_minor > 0 ? 'text-fg' : 'text-bad'">{{ setup.money(data.balance_minor) }}</dd>
                </div>
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.scholarships.students') }}</dt>
                    <dd class="tabular mt-1 text-[18px] font-semibold text-fg">{{ formatNumber(counts.awarded) }}<span v-if="data.seats" class="text-[13px] font-normal text-muted"> / {{ formatNumber(data.seats) }}</span></dd>
                    <dd v-if="counts.waiting" class="text-[12.5px] text-warn">{{ t('education_fees.scholarships.waiting_count', { count: counts.waiting }) }}</dd>
                </div>
                <div class="card px-4 py-3">
                    <dt class="text-[12px] text-muted">{{ t('education_fees.scholarships.runs') }}</dt>
                    <dd class="mt-1 text-[13.5px] font-medium text-fg">{{ day(data.starts_on) }} – {{ data.ends_on ? day(data.ends_on) : t('education_fees.scholarships.no_end') }}</dd>
                    <dd><AppBadge :tone="requestTone(data.status)" dot>{{ t(`education_fees.scholarships.statuses.${data.status}`) }}</AppBadge></dd>
                </div>
            </dl>
            <p v-if="data.criteria" class="mb-5 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg"><span class="font-semibold">{{ t('education_fees.scholarships.criteria') }}:</span> {{ data.criteria }}</p>

            <section class="card">
                <header class="flex items-center gap-2 border-b border-line px-5 py-3">
                    <Users class="size-4 text-muted" aria-hidden="true" />
                    <h2 class="flex-1 text-[13.5px] font-semibold text-fg">{{ t('education_fees.scholarships.students') }}</h2>
                    <span v-if="left !== null" class="text-[12.5px] text-muted">{{ t('education_fees.scholarships.seats_left', { count: left }) }}</span>
                </header>
                <EmptyState v-if="!awards.length" :icon="UserPlus" :title="t('education_fees.scholarships.no_awards')" :text="t('education_fees.scholarships.no_awards_text')" compact>
                    <AppButton v-if="can && data.status === 'open'" variant="primary" :icon="UserPlus" @click="choosing = true">{{ t('education_fees.scholarships.choose') }}</AppButton>
                </EmptyState>
                <ul v-else class="divide-y divide-line">
                    <li v-for="award in awards" :key="award.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                        <span class="min-w-0 basis-full sm:basis-0 sm:flex-1">
                            <RouterLink class="block truncate text-[14px] font-medium text-fg hover:underline" :to="{ name: 'fees-student', params: { id: award.student_id } }">{{ award.student?.name ?? '—' }}</RouterLink>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ award.student?.code }}</span> · {{ day(award.starts_on) }}<template v-if="award.ends_on"> – {{ day(award.ends_on) }}</template>
                                <template v-if="award.status === 'pending'"> · {{ t('education_fees.approvals.asked_by', { name: people[award.requested_by] ?? '—' }) }}</template>
                                <template v-if="award.decision_note"> · {{ award.decision_note }}</template>
                            </span>
                        </span>
                        <AppBadge :tone="requestTone(award.status)" dot>{{ t(`education_fees.request_statuses.${award.status}`) }}</AppBadge>
                        <span v-if="can && ['pending', 'active'].includes(award.status)" class="ms-auto flex gap-2 print:hidden">
                            <AppButton v-if="data.pays_as === 'fund' && award.status === 'active'" size="sm" variant="ghost" :icon="Wallet" @click="stipendFor = award">{{ t('education_fees.stipends.ask_short') }}</AppButton>
                            <AppButton size="sm" variant="danger-soft" :icon="XCircle" @click="ending = award">{{ t(award.status === 'pending' ? 'education_fees.scholarships.withdraw' : 'education_fees.scholarships.end') }}</AppButton>
                        </span>
                    </li>
                </ul>
            </section>
        </template>

        <SchemeDialog :open="editing" :scheme="data" :donors="donors.data.value?.data ?? []" @close="editing = false" @saved="editing = false; scheme.reload()" />
        <ChooseStudentsDialog :open="choosing" :scheme="data ? { ...data, ...counts } : null" @close="choosing = false" @saved="choosing = false; scheme.reload()" />
        <StipendDialog :open="stipendFor !== null" :award="stipendFor" :balance="data?.balance_minor ?? null" @close="stipendFor = null" @saved="stipendFor = null" />
        <ReasonDialog :open="ending !== null" :title="t('education_fees.scholarships.end_title', { name: ending?.student?.name ?? '' })" :label="t('education_fees.scholarships.end_reason')"
            :confirm-label="t('education_fees.scholarships.end')" :busy="busy" @close="ending = null" @submit="endAward" />
    </PageFrame>
</template>
